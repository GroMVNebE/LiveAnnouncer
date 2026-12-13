<?php

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Schedule
{
    // Конвертация времени с указанием timezone в UTC
    public static function localStart(string $input, string $zone): DateTimeImmutable
    {
        // Получаем время из строки с указанием переданного часового пояса
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input, new DateTimeZone($zone));
        // Проверяем корректность разбора времени
        if (!$start || $start->format('Y-m-d\TH:i') !== $input) {
            throw new InvalidArgumentException('Это время не существует в выбранном часовом поясе');
        }
        // Меняем часовой пояс на UTC и возвращаем результат
        return $start->setTimezone(new DateTimeZone('UTC'));
    }

    // Выбор ближайшей ячейки в расписании
    public static function closest(iterable $occurrences, DateTimeImmutable $start): ?int
    {
        $closest = null;
        // Допуск - час
        $distance = 3601;
        foreach ($occurrences as $occurrence) {
            // Вычисвляем разницу во времени между запланированным и переданным временами начала трансляции
            $difference = abs((new DateTimeImmutable($occurrence->starts_at))->getTimestamp() - $start->getTimestamp());
            // Сохраняем результат с минимальной разницей (ближайший)
            if ($difference < $distance) {
                $closest = $occurrence->id;
                $distance = $difference;
            }
        }
        // Возвращаем id ближайшей ячейки расписания или null, если не нашли
        return $closest;
    }
}
