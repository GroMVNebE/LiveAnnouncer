<?php

namespace App\Http;

use App\Application\Activity;
use App\Application\ServiceJob;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class WebhookController
{
    public function __invoke(Request $request)
    {
        $id = (string) $request->header('Twitch-Eventsub-Message-Id');
        $timestamp = (string) $request->header('Twitch-Eventsub-Message-Timestamp');
        $signature = (string) $request->header('Twitch-Eventsub-Message-Signature');
        $secret = (string) config('services.twitch.eventsub_secret');
        $raw = $request->getContent();
        $epoch = strtotime($timestamp);
        abort_unless(strlen($secret) >= 10 && $id !== '' && strlen($id) <= 255 && $epoch !== false
            && abs(now()->timestamp - $epoch) <= 600
            && hash_equals('sha256='.hash_hmac('sha256', $id.$timestamp.$raw, $secret), $signature), 403);
        $body = json_decode($raw, true);
        abort_unless(is_array($body), 400);
        $type = data_get($body, 'subscription.type');
        $broadcaster = data_get($body, 'subscription.condition.broadcaster_user_id');
        abort_unless(is_string($broadcaster) && ctype_digit($broadcaster)
            && in_array($type, ['stream.online', 'stream.offline'], true), 400);
        $channel = Channel::where('broadcaster_id', $broadcaster)->first();
        if (!$channel) {
            return response()->noContent();
        }
        $messageType = $request->header('Twitch-Eventsub-Message-Type');
        if ($messageType === 'webhook_callback_verification') {
            abort_unless(is_string($body['challenge'] ?? null), 400);
            return response($body['challenge'], 200, ['Content-Type' => 'text/plain']);
        }
        if ($messageType === 'revocation') {
            $key = $type === 'stream.online' ? 'online_subscription' : 'offline_subscription';
            $subscription = data_get($body, 'subscription.id');
            if (is_string($subscription) && $channel->$key === $subscription) {
                $channel->update([$key => null]);
                Activity::write($channel->id, 'EventSub', 'Twitch отозвал подписку '.$type.'.');
            }
            return response()->noContent();
        }
        $event = $body['event'] ?? [];
        abort_unless($messageType === 'notification' && is_array($event)
            && ($event['broadcaster_user_id'] ?? null) === $broadcaster, 400);
        if ($type === 'stream.online') {
            abort_unless(!empty($event['id']) && is_string($event['id']) && strlen($event['id']) <= 255
                && is_string($event['started_at'] ?? null) && strtotime($event['started_at']) !== false, 400);
        }
        DB::transaction(function () use ($id, $type, $event, $epoch, $channel) {
            if (DB::table('inbound_events')->insertOrIgnore([
                'channel_id' => $channel->id, 'message_id' => $id, 'type' => $type,
                'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                'occurred_at' => Carbon::createFromTimestampUTC($epoch),
            ])) {
                ServiceJob::dispatch('event', DB::table('inbound_events')->where('message_id', $id)->value('id'));
            }
        });
        return response()->noContent();
    }
}
