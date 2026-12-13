<?php

namespace Tests;

use App\Application\Announcements;
use App\Application\Integrations;
use App\Infrastructure\External\ProviderError;
use App\Application\ScheduleService;
use App\Application\StreamEvents;
use App\Domain\Schedule;
use App\Infrastructure\Persistence\Channel;
use App\Infrastructure\Persistence\User;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class ServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('streams_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->freezeTime();
        config([
            'services.twitch.client_id' => 'fake-client',
            'services.twitch.client_secret' => 'fake-secret',
            'services.twitch.eventsub_secret' => 'test-webhook-secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_registration_pages_and_access_control(): void
    {
        $other = $this->channel('other');
        $otherSlot = $this->slot($other);
        $this->get('/')->assertRedirect('/login');
        $this->get('/register')->assertOk()->assertSee('Создать кабинет');
        $this->post('/register', [
            'name' => 'Автор', 'email' => 'author@example.test', 'password' => 'correct-horse',
            'password_confirmation' => 'correct-horse', 'role' => 'admin',
        ])->assertRedirect('/');
        $this->assertAuthenticated();
        foreach (['/', '/integrations', '/templates', '/journal'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/admin/users')->assertForbidden();
        $this->get("/schedule/{$otherSlot}/edit")->assertNotFound();
        $this->delete("/schedule/{$otherSlot}")->assertNotFound();
        $this->post('/schedule', $this->form())->assertRedirect('/');
        $mine = DB::table('occurrences')->where('title', 'Мой эфир')->first();
        self::assertNotNull($mine);
        $this->get("/schedule/{$mine->id}/edit")->assertOk();
        $this->patch("/schedule/{$mine->id}", ['title' => 'Обновлённый эфир'] + $this->form())->assertRedirect('/');
        $this->delete("/schedule/{$mine->id}")->assertRedirect('/');
        $this->assertDatabaseMissing('occurrences', ['id' => $mine->id]);
    }

    public function test_import_is_repeatable_and_cancellation_edits_original_post(): void
    {
        $channel = $this->channel();
        $segment = $this->segment();
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'app', 'expires_in' => 3600]),
            'api.twitch.tv/helix/schedule?*' => Http::sequence()
                ->push(['data' => ['segments' => [$segment]]])
                ->push(['data' => ['segments' => [$segment]]])
                ->push(['data' => ['segments' => [array_replace($segment, ['canceled_until' => $segment['end_time']])]]]),
            'api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 17]]),
            'api.telegram.org/*/editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => 17]]),
        ]);
        $schedule = app(ScheduleService::class);
        $schedule->sync($channel);
        $schedule->sync($channel);
        $this->assertDatabaseCount('occurrences', 1);
        $posts = app(Announcements::class);
        $posts->scan();
        $post = DB::table('announcements')->first();
        $this->assertDatabaseHas('announcements', ['id' => $post->id, 'state' => 'planned']);
        $posts->send($post->id, 'post');
        $schedule->sync($channel);
        $posts->edit($post->id);
        $this->assertDatabaseHas('occurrences', ['external_id' => 'weekly-current', 'cancelled' => true]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/editMessageText')
            && $request['message_id'] === 17 && str_contains($request['text'], 'отменена'));
    }

    public function test_creating_a_weekly_series_and_updating_it_through_the_web(): void
    {
        $channel = $this->channel();
        $segment = $this->segment();
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'app', 'expires_in' => 3600]),
            'api.twitch.tv/helix/schedule/segment?*' => Http::response(['data' => ['segments' => [$segment]]]),
            'api.twitch.tv/helix/schedule?*' => Http::response(['data' => ['segments' => [$segment]]]),
        ]);
        $this->actingAs($channel->user)->post('/twitch/schedule/series', $this->form())->assertRedirect('/');
        $slot = DB::table('occurrences')->where('external_id', 'weekly-current')->first();
        self::assertNotNull($slot);
        $this->post('/twitch/schedule/update/'.$slot->id, $this->form())->assertRedirect('/');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/schedule/segment?')
            && ($request->data()['is_recurring'] ?? null) === true && $request->hasHeader('Authorization', 'Bearer user-token'));
        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && !isset($request->data()['start_time']) && str_contains($request->url(), 'id=weekly-current'));
    }

    public function test_signed_events_send_once_and_update_the_same_post_when_a_vod_appears(): void
    {
        $channel = $this->channel();
        $this->slot($channel);
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'app', 'expires_in' => 3600]),
            'api.twitch.tv/helix/videos?*' => Http::sequence()->push(['data' => []])->push(['data' => [
                ['stream_id' => 'old', 'viewable' => 'public', 'url' => 'https://www.twitch.tv/videos/12'],
                ['stream_id' => 'stream-one', 'viewable' => 'public', 'url' => 'https://www.twitch.tv/videos/34'],
            ]]),
            'api.telegram.org/*/sendMessage' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 70]])
                ->push(['ok' => true, 'result' => ['message_id' => 71]]),
            'api.telegram.org/*/editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => 70]]),
        ]);
        $posts = app(Announcements::class);
        $posts->scan();
        $posts->scan();
        $this->assertDatabaseCount('deliveries', 1);
        $post = DB::table('announcements')->first();
        $posts->send($post->id, 'post');
        $this->signed('stream.online', 'expired', now()->subMinutes(11)->toIso8601String())->assertForbidden();
        $this->signed('stream.online', 'bad', now()->toIso8601String(), valid: false)->assertForbidden();
        $this->signed('stream.online', 'verification', now()->toIso8601String(), 'webhook_callback_verification')
            ->assertOk()->assertContent('challenge-text');
        $this->signed('stream.online', 'online', now()->toIso8601String())->assertNoContent();
        $this->signed('stream.online', 'online', now()->toIso8601String())->assertNoContent();
        $this->assertDatabaseCount('inbound_events', 1);
        $streams = app(StreamEvents::class);
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();
        $streams->process(DB::table('inbound_events')->value('id'));
        $posts->edit($post->id);
        $posts->send($post->id, 'start');
        $posts->send($post->id, 'start');
        $this->travel(2)->minutes();
        $this->signed('stream.offline', 'offline', now()->toIso8601String())->assertNoContent();
        $streams->process(DB::table('inbound_events')->where('type', 'stream.offline')->value('id'));
        $posts->edit($post->id);
        $broadcast = DB::table('broadcasts')->first();
        $streams->archive($broadcast->id);
        $this->assertDatabaseHas('broadcasts', ['id' => $broadcast->id, 'vod_url' => null]);
        $streams->archive($broadcast->id);
        $posts->edit($post->id);
        $this->assertDatabaseHas('announcements', ['id' => $post->id, 'message_id' => 70, 'state' => 'finished']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/editMessageText')
            && $request['message_id'] === 70 && str_contains($request['text'], '/videos/34'));
        self::assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')));
    }

    public function test_unplanned_stream_with_ambiguous_send_waits_for_manual_retry(): void
    {
        $channel = $this->channel();
        $this->slot($channel, hours: 3);
        Http::fake(['api.telegram.org/*/sendMessage' => Http::sequence()
            ->pushFailedConnection()
            ->push(['ok' => true, 'result' => ['message_id' => 91]])]);
        $this->signed('stream.online', 'unplanned', now()->toIso8601String())->assertNoContent();
        app(StreamEvents::class)->process(DB::table('inbound_events')->value('id'));
        $post = DB::table('announcements')->first();
        self::assertNull($post->occurrence_id);
        $posts = app(Announcements::class);
        $posts->send($post->id, 'post');
        $posts->send($post->id, 'post');
        $delivery = DB::table('deliveries')->first();
        self::assertSame('uncertain', $delivery->status);
        $this->actingAs($channel->user)->post("/journal/{$delivery->id}/retry", ['confirm' => 'on'])->assertRedirect();
        $posts->send($post->id, 'post');
        $this->assertDatabaseHas('announcements', ['id' => $post->id, 'message_id' => 91]);
    }

    public function test_timezone_changes_local_display_without_rewriting_the_instant(): void
    {
        $channel = $this->channel();
        $this->actingAs($channel->user)->post('/schedule', $this->form())->assertRedirect('/');
        $start = DB::table('occurrences')->value('starts_at');
        $this->post('/templates', ['timezone' => 'Asia/Tokyo', 'lead_minutes' => 45])->assertRedirect();
        self::assertSame($start, DB::table('occurrences')->value('starts_at'));
        $this->get('/')->assertOk()->assertSee('Asia/Tokyo');
        self::assertSame('16:00', Schedule::localStart('2027-01-03T19:00', 'Europe/Moscow')->format('H:i'));
    }

    public function test_affiliate_can_export_an_existing_local_occurrence(): void
    {
        $channel = $this->channel();
        $channel->update(['broadcaster_type' => 'affiliate']);
        $slot = $this->slot($channel);
        $segment = array_replace($this->segment(), ['id' => 'single', 'is_recurring' => false]);
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'app', 'expires_in' => 3600]),
            'api.twitch.tv/helix/schedule/segment?*' => Http::response(['data' => ['segments' => [$segment]]]),
            'api.twitch.tv/helix/schedule?*' => Http::response(['data' => ['segments' => [$segment]]]),
        ]);
        $this->actingAs($channel->user)->post('/twitch/schedule/export/'.$slot)->assertRedirect('/');
        $this->assertDatabaseCount('occurrences', 1);
        $this->assertDatabaseHas('occurrences', ['id' => $slot, 'external_id' => 'single', 'recurring' => false]);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/schedule/segment?')
            && ($request->data()['is_recurring'] ?? null) === false);
    }

    public function test_eventsub_refreshes_rejected_app_token_and_recovers_existing_subscription(): void
    {
        config(['app.url' => 'https://example.test']);
        $channel = $this->channel();
        $existing = [
            'condition' => ['broadcaster_user_id' => '31337'],
            'transport' => ['callback' => 'https://example.test/webhooks/twitch/eventsub'],
            'status' => 'enabled',
        ];
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::sequence()
                ->push(['access_token' => 'expired', 'expires_in' => 3600])
                ->push(['access_token' => 'fresh', 'expires_in' => 3600]),
            'api.twitch.tv/helix/eventsub/subscriptions*' => Http::sequence()
                ->push([], 401)
                ->push(['data' => [['id' => 'start']]], 202)
                ->push([], 409)
                ->push(['data' => [
                    $existing + ['type' => 'stream.online', 'id' => 'start'],
                    $existing + ['type' => 'stream.offline', 'id' => 'end'],
                ]]),
        ]);
        app(Integrations::class)->subscriptions($channel, true);
        $channel->refresh();
        self::assertSame('start', $channel->online_subscription);
        self::assertSame('end', $channel->offline_subscription);
        self::assertSame('user-token', $channel->access_token);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fresh')
            && ($request->data()['type'] ?? null) === 'stream.online');
        Http::assertSentCount(6);
    }

    public function test_eventsub_stops_after_one_retry_and_identifies_the_failed_request(): void
    {
        config(['app.url' => 'https://example.test']);
        $channel = $this->channel();
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'invalid', 'expires_in' => 3600]),
            'api.twitch.tv/helix/eventsub/subscriptions*' => Http::response(['message' => 'private data'], 401),
        ]);
        try {
            app(Integrations::class)->subscriptions($channel, true);
            self::fail('Ожидался отказ Twitch');
        } catch (ProviderError $error) {
            self::assertSame('Twitch отклонил запрос (EventSub, создание stream.online) (HTTP 401).', $error->getMessage());
        }
        Http::assertSentCount(4);
        self::assertNull($channel->fresh()->online_subscription);
    }

    public function test_telegram_connection_reports_the_failed_method_without_exposing_the_token(): void
    {
        $this->actingAs($this->channel()->user);
        $token = '1234567:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        Http::fake([
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1234567]]),
            'api.telegram.org/*/getChat' => Http::response([
                'ok' => false, 'error_code' => 400, 'description' => "Bad Request: chat not found $token",
            ], 400),
        ]);
        $this->post('/integrations/telegram', ['bot_token' => $token, 'chat' => '@test_channel'])
            ->assertSessionHasErrors([
                'integration' => 'Telegram отклонил запрос getChat (HTTP 400). Bad Request: chat not found [скрыто]',
            ]);
        Http::assertSentCount(2);
    }

    public function test_oauth_state_and_telegram_permissions_are_checked_and_tokens_are_encrypted(): void
    {
        $user = User::create(['name' => 'Test', 'email' => 'connect@example.test', 'password' => 'correct-horse']);
        $this->actingAs($user);
        $this->get('/integrations/twitch/callback?state=bad&code=invalid')->assertForbidden();
        $botSecret = '1234567:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        Http::fake([
            'id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'user-secret', 'refresh_token' => 'refresh-secret']),
            'id.twitch.tv/oauth2/validate' => Http::response(['user_id' => '31337', 'scopes' => ['channel:manage:schedule']]),
            'api.twitch.tv/helix/users?*' => Http::response(['data' => [['id' => '31337', 'login' => 'live_test']]]),
            'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1234567]]),
            'api.telegram.org/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => -100123456789, 'type' => 'channel']]),
            'api.telegram.org/*/getChatMember' => Http::sequence()
                ->push(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => false]])
                ->push(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]),
        ]);
        $redirect = $this->get('/integrations/twitch/connect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->get('/integrations/twitch/callback?'.http_build_query(['state' => $query['state'], 'code' => 'valid']))
            ->assertRedirect('/integrations');
        $this->get('/integrations/twitch/callback?'.http_build_query(['state' => $query['state'], 'code' => 'again']))
            ->assertForbidden();
        $this->post('/integrations/telegram', ['bot_token' => $botSecret, 'chat' => '@test_channel'])
            ->assertSessionHasErrors('integration');
        $this->post('/integrations/telegram', ['bot_token' => $botSecret, 'chat' => '@test_channel'])->assertRedirect();
        $row = DB::table('channels')->where('user_id', $user->id)->first();
        self::assertNotSame('user-secret', $row->access_token);
        self::assertNotSame('refresh-secret', $row->refresh_token);
        self::assertNotSame($botSecret, $row->bot_token);
        self::assertSame($botSecret, Channel::findOrFail($row->id)->bot_token);
        $this->assertDatabaseCount('jobs', 2);
    }

    private function channel(string $suffix = 'owner'): Channel
    {
        $user = User::create(['name' => $suffix, 'email' => $suffix.'@example.test', 'password' => 'correct-horse']);
        return Channel::create([
            'user_id' => $user->id, 'broadcaster_id' => '31337', 'twitch_login' => 'example',
            'broadcaster_type' => '', 'access_token' => 'user-token', 'refresh_token' => 'refresh-token',
            'validated_at' => now(), 'chat_id' => -100123456789, 'bot_id' => 1234567,
            'bot_token' => 'test-bot-token',
        ]);
    }

    private function form(): array
    {
        return ['title' => 'Мой эфир', 'start' => now()->addHours(2)->timezone('Europe/Moscow')->format('Y-m-d\TH:i'), 'duration' => 60];
    }

    private function slot(Channel $channel, int $hours = 0): int
    {
        $start = now()->addHours($hours)->addMinutes(30);
        return DB::table('occurrences')->insertGetId([
            'channel_id' => $channel->id, 'title' => 'Тестовый эфир',
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
        ]);
    }

    private function segment(): array
    {
        return ['id' => 'weekly-current', 'title' => 'Серия', 'is_recurring' => true,
            'start_time' => now()->addMinutes(30)->toIso8601String(), 'end_time' => now()->addMinutes(90)->toIso8601String(),
            'canceled_until' => null, 'category' => ['id' => '509658', 'name' => 'Just Chatting']];
    }

    private function signed(string $type, string $id, string $time, string $messageType = 'notification', bool $valid = true)
    {
        $body = json_encode([
            'subscription' => ['type' => $type, 'condition' => ['broadcaster_user_id' => '31337']],
            'challenge' => 'challenge-text',
            'event' => ['broadcaster_user_id' => '31337', 'id' => 'stream-one', 'started_at' => $time],
        ], JSON_THROW_ON_ERROR);
        return $this->call('POST', '/webhooks/twitch/eventsub', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_TWITCH_EVENTSUB_MESSAGE_ID' => $id,
            'HTTP_TWITCH_EVENTSUB_MESSAGE_TIMESTAMP' => $time,
            'HTTP_TWITCH_EVENTSUB_MESSAGE_TYPE' => $messageType,
            'HTTP_TWITCH_EVENTSUB_MESSAGE_SIGNATURE' => 'sha256='.hash_hmac('sha256', $id.$time.$body, $valid ? 'test-webhook-secret' : 'other'),
        ], content: $body);
    }
}
