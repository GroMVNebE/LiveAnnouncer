<?php

namespace App\Http;

use App\Application\Announcements;
use App\Application\Integrations;
use App\Application\ScheduleService;
use App\Application\ServiceJob;
use App\Application\Twitch;
use App\Domain\AnnouncementState;
use App\Domain\Schedule;
use App\Infrastructure\Persistence\Channel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class DashboardController
{
    public function index(Request $request)
    {
        $channel = $this->channel($request);
        $slots = DB::table('occurrences')->where('channel_id', $channel->id)
            ->where('starts_at', '>=', now()->subDays(7))
            ->orderBy('starts_at')->orderBy('id')->paginate(30);
        return view('schedule', compact('channel', 'slots'));
    }

    public function edit(Request $request, int $slot)
    {
        return view('slot', ['slot' => $this->slot($this->channel($request), $slot)]);
    }

    public function saveLocal(Request $request, Announcements $posts, ?int $slot = null)
    {
        $channel = $this->channel($request);
        $data = $this->fields($request, true);
        $start = Carbon::instance($this->start($request, $data['start']));
        abort_if($start->isPast(), 422, 'Выберите время в будущем.');
        $fields = [
            'title' => $data['title'], 'category_name' => $data['category_name'] ?? null,
            'category_id' => $data['category_id'] ?? null, 'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes((int) $data['duration']),
        ];
        DB::transaction(function () use ($channel, $fields, $slot, $posts) {
            DB::table('channels')->where('id', $channel->id)->lockForUpdate()->first();
            if ($slot === null) {
                DB::table('occurrences')->insert($fields + ['channel_id' => $channel->id]);
                return;
            }
            $current = $this->slot($channel, $slot);
            abort_if($current->external_id || $current->cancelled || strtotime($current->starts_at) <= now()->timestamp, 409);
            DB::table('occurrences')->where('id', $slot)->update($fields);
            $posts->changed($slot);
        });
        return redirect()->route('schedule')->with('notice', 'Запись сохранена.');
    }

    public function cancelLocal(Request $request, Announcements $posts, int $slot)
    {
        $channel = $this->channel($request);
        DB::transaction(function () use ($channel, $slot, $posts) {
            DB::table('channels')->where('id', $channel->id)->lockForUpdate()->first();
            $current = $this->slot($channel, $slot);
            abort_if($current->external_id || strtotime($current->starts_at) <= now()->timestamp, 409);
            $posts->cancel($slot);
            if (DB::table('announcements')->where('occurrence_id', $slot)->exists()) {
                DB::table('occurrences')->where('id', $slot)->update(['cancelled' => true]);
            } else {
                DB::table('occurrences')->where('id', $slot)->delete();
            }
        });
        return redirect()->route('schedule')->with('notice', 'Запись снята с расписания.');
    }

    public function remote(Request $request, ScheduleService $schedule, string $action, ?int $slot = null)
    {
        abort_unless(in_array($action, ['series', 'export', 'update', 'cancel', 'delete'], true)
            && ($action === 'series') === ($slot === null), 404);
        $channel = $this->channel($request);
        $occurrence = $slot === null ? null : $this->slot($channel, $slot);
        $fields = [];
        if ($action === 'delete') {
            $request->validate(['confirm' => 'accepted']);
        }
        if ($action === 'series' || $action === 'update') {
            $move = $action === 'series' || !$occurrence->recurring;
            $data = $this->fields($request, $move);
            $fields = ['title' => $data['title'], 'duration' => (int) $data['duration']];
            if (!empty($data['category_id'])) {
                $fields['category_id'] = $data['category_id'];
            }
            if ($move) {
                $start = Carbon::instance($this->start($request, $data['start']));
                abort_if($start->isPast(), 422, 'Выберите время в будущем.');
                $fields += ['start_time' => $start->toIso8601String(), 'timezone' => $request->user()->timezone];
            }
            if ($action === 'series') {
                $fields['is_recurring'] = true;
            }
        }
        if ($action === 'export') {
            $fields = [
                'title' => $occurrence->title, 'start_time' => Carbon::parse($occurrence->starts_at)->toIso8601String(),
                'timezone' => $request->user()->timezone, 'is_recurring' => false,
                'duration' => (int) ((strtotime($occurrence->ends_at) - strtotime($occurrence->starts_at)) / 60),
            ];
            if ($occurrence->category_id) {
                $fields['category_id'] = $occurrence->category_id;
            }
        }
        $schedule->change($channel, $action, $occurrence, $fields);
        return redirect()->route('schedule')->with('notice', 'Twitch принял изменения.');
    }

    public function integrationPage(Request $request)
    {
        return view('integrations', ['channel' => $this->channel($request)]);
    }

    public function authorizeTwitch(Request $request, Twitch $twitch)
    {
        $state = Str::random(48);
        $url = $twitch->authorizationUrl($state);
        $request->session()->put('twitch_state', ['value' => $state, 'expiry' => now()->addMinutes(10)->timestamp]);
        return redirect()->away($url);
    }

    public function twitchCallback(Request $request, Integrations $integrations)
    {
        $state = $request->session()->pull('twitch_state');
        abort_unless($state && $state['expiry'] >= now()->timestamp
            && hash_equals($state['value'], (string) $request->string('state')), 403);
        if (!$request->filled('code')) {
            return redirect()->route('integrations')->withErrors(['integration' => 'Доступ Twitch не предоставлен.']);
        }
        $integrations->connectTwitch($this->channel($request), (string) $request->string('code'));
        return redirect()->route('integrations')->with('notice', 'Twitch подключён. Импорт и регистрация EventSub выполняются в фоне.');
    }

    public function telegram(Request $request, Integrations $integrations)
    {
        $data = $request->validate([
            'bot_token' => ['required', 'string', 'regex:/^\d{5,20}:[A-Za-z0-9_-]{20,100}$/D'],
            'chat' => ['required', 'string', 'regex:/^(?:-100\d{5,16}|@[A-Za-z0-9_]{5,32})$/D'],
        ]);
        $integrations->connectTelegram($this->channel($request), $data['bot_token'], $data['chat']);
        return back()->with('notice', 'Telegram-канал подключён.');
    }

    public function sync(Request $request, ScheduleService $schedule)
    {
        $channel = $this->channel($request);
        abort_unless($channel->broadcaster_id, 422, 'Сначала подключите Twitch.');
        $schedule->sync($channel);
        return back()->with('notice', 'Расписание обновлено.');
    }

    public function subscribe(Request $request)
    {
        $channel = $this->channel($request);
        abort_unless($channel->broadcaster_id, 422, 'Сначала подключите Twitch.');
        ServiceJob::dispatch('subscribe', $channel->id, 'recheck');
        return back()->with('notice', 'Регистрация подписок поставлена в очередь.');
    }

    public function templates(Request $request)
    {
        return view('templates', ['defaults' => AnnouncementState::defaults()]);
    }

    public function saveTemplates(Request $request)
    {
        $data = $request->validate([
            'timezone' => 'required|timezone:all', 'lead_minutes' => 'required|integer|min:1|max:1440',
            'templates' => 'array:planned,live,finished,cancelled', 'templates.*' => 'nullable|string|max:3000',
        ]);
        $request->user()->update($data);
        return back()->with('notice', 'Настройки анонсов сохранены.');
    }

    public function journal(Request $request)
    {
        $channel = $this->channel($request);
        $activity = DB::table('activity')->where('channel_id', $channel->id)->orderByDesc('id')->paginate(20);
        $deliveries = DB::table('deliveries as d')->join('announcements as a', 'a.id', '=', 'd.announcement_id')
            ->leftJoin('occurrences as o', 'o.id', '=', 'a.occurrence_id')
            ->where('a.channel_id', $channel->id)->orderByDesc('d.id')
            ->select('d.*', 'a.message_id', 'o.title')->paginate(20, pageName: 'deliveries');
        return view('journal', compact('activity', 'deliveries'));
    }

    public function retry(Request $request, Announcements $posts, int $delivery)
    {
        $request->validate(['confirm' => 'accepted']);
        $posts->retry($this->channel($request), $delivery);
        return back()->with('notice', 'Повторная отправка поставлена в очередь.');
    }

    private function channel(Request $request): Channel
    {
        return Channel::firstOrCreate(['user_id' => $request->user()->id]);
    }

    private function slot(Channel $channel, int $slot): object
    {
        return DB::table('occurrences')->where('channel_id', $channel->id)->find($slot) ?? abort(404);
    }

    private function fields(Request $request, bool $start): array
    {
        return $request->validate([
            'title' => 'required|string|max:140', 'duration' => 'required|integer|min:30|max:1380',
            'category_id' => 'nullable|digits_between:1,20', 'category_name' => 'nullable|string|max:120',
        ] + ($start ? ['start' => 'required|date_format:Y-m-d\TH:i'] : []));
    }

    private function start(Request $request, string $value): \DateTimeImmutable
    {
        try {
            return Schedule::localStart($value, $request->user()->timezone);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['start' => $error->getMessage()]);
        }
    }
}
