<?php
require_once __DIR__ . '/../app.php';

$now = new DateTimeImmutable();
$upcoming = static fn(string $day, int $hour): string =>
    ($now->format('l') === $day && $now->setTime($hour, 0) > $now ? $now : $now->modify("next $day"))->format('Y-m-d');
$friday = $upcoming('Friday', 13);
$sunday = $upcoming('Sunday', 12);
$tomorrow = $now->modify('+1 day')->format('Y-m-d');

foreach ([
    ['Rechnung bezahlen fr um 13', 'Rechnung bezahlen', "$friday 13:00:00"],
    ['fr um 13 Rechnung bezahlen', 'Rechnung bezahlen', "$friday 13:00:00"],
    ['Rechnung bezahlen am Fr. um 13 Uhr', 'Rechnung bezahlen', "$friday 13:00:00"],
    ['So um 12 Pfanne Bilder machen', 'Pfanne Bilder machen', "$sunday 12:00:00"],
    ['Pfanne Bilder machen So. um 12', 'Pfanne Bilder machen', "$sunday 12:00:00"],
    ['Pay invoice on Friday at 1pm', 'Pay invoice', "$friday 13:00:00"],
    ['Tomorrow at 9 am call the dentist', 'call the dentist', "$tomorrow 09:00:00"],
    ['Bügeln morgen früh', 'Bügeln', "$tomorrow 08:00:00"],
    ['Abgabe 28.02.2026', 'Abgabe', '2026-02-28 09:00:00'],
    ['Review version 2.3.4', 'Review version 2.3.4', null],
    ['Buy supplies 29.02.2026', 'Buy supplies 29.02.2026', null],
    ['morgen um 25:99 Zahnarzt', 'morgen um 25:99 Zahnarzt', null],
    ['Frühstück vorbereiten', 'Frühstück vorbereiten', null],
    ['So funktioniert es', 'So funktioniert es', null],
    ['Mach es so', 'Mach es so', null],
    ['Bis Freitag', 'Bis Freitag', null],
    ['morgen', 'morgen', null],
] as [$input, $title, $active_at]) {
    $actual = schedule_from_task_title($input);
    if ($actual !== compact('title', 'active_at')) {
        throw new RuntimeException("Unexpected schedule for: $input");
    }
}

foreach (['11:00' => '2026-11-29', '12:00' => '2026-12-06', '13:00' => '2026-12-06'] as $clock => $date) {
    $now = new DateTimeImmutable("2026-11-29 $clock Europe/Berlin");
    $result = parse_date_tag('So um 12', $now);
    if ($result !== ['date' => $date, 'time' => '12:00', 'rest' => '']) {
        throw new RuntimeException("Unexpected Sunday schedule at $clock");
    }
}

$sundayTask = parse_todo_text('So um 12 Pfanne Bilder machen');
if ($sundayTask['title'] !== 'Pfanne Bilder machen' || $sundayTask['date'] !== $sunday || $sundayTask['time'] !== '12:00') {
    throw new RuntimeException('Telegram must extract the Sunday and time from the task.');
}

$telegram = parse_todo_text('Rechnung bezahlen fr um 13 #Haushalt +Peter p1');
if ($telegram !== [
    'title' => 'Rechnung bezahlen', 'date' => $friday, 'time' => '13:00',
    'priority' => 1, 'emails' => ['Peter'], 'tags' => ['Haushalt'],
]) {
    throw new RuntimeException('Telegram date parsing must preserve its other shortcuts.');
}

echo "Date parsing checks passed.\n";
