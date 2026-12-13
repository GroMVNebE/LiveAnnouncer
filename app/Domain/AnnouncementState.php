<?php

namespace App\Domain;

enum AnnouncementState: string
{
    case Planned = 'planned';
    case Live = 'live';
    case Finished = 'finished';
    case Cancelled = 'cancelled';

    public static function defaults(): array
    {
        return [
            'planned' => "Предстоящая трансляция: {title}\nНачало: {start}\n{twitch}",
            'live' => "В эфире: {title}\n{twitch}",
            'finished' => "Трансляция завершена: {title}\n{vod}",
            'cancelled' => 'Трансляция отменена: {title}',
        ];
    }

    public function render(array $templates, array $values): string
    {
        $text = trim(strtr($templates[$this->value] ?? self::defaults()[$this->value], $values));

        $text = $text !== '' ? $text : trim(strtr(self::defaults()[$this->value], $values));
        $vod = $this === self::Finished ? ($values['{vod}'] ?? '') : '';
        $text = mb_substr($text, 0, 4096);
        if ($vod !== '' && !str_contains($text, $vod)) {
            return rtrim(mb_substr($text, 0, 4095 - mb_strlen($vod)))."\n".$vod;
        }

        return $text;
    }
}
