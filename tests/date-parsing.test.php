<?php
require_once __DIR__ . '/../app.php';

$now = new DateTimeImmutable();
$upcoming = static fn(string $day, int $hour): string =>
    ($now->format('l') === $day && $now->setTime($hour, 0) > $now ? $now : $now->modify("next $day"))->format('Y-m-d');
$friday = $upcoming('Friday', 13);
$sunday = $upcoming('Sunday', 12);
$tomorrow = $now->modify('+1 day')->format('Y-m-d');
$pickupDate = $now->setDate((int) $now->format('Y'), 12, 5)->setTime(10, 0);
if ($pickupDate <= $now) $pickupDate = $pickupDate->modify('+1 year');
$december5 = $pickupDate->format('Y-m-d');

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
    ['1.8.27 bald führerschein tauschen', 'bald führerschein tauschen', '2027-08-01 09:00:00'],
    ['Führerschein tauschen 01.08.27 um 13', 'Führerschein tauschen', '2027-08-01 13:00:00'],
    ['Abholung 5.12 10:00', 'Abholung', "$december5 10:00:00"],
    ['5.12. 10:00 Abholung', 'Abholung', "$december5 10:00:00"],
    ['Abholung 5.12 10 Uhr', 'Abholung', "$december5 10:00:00"],
    ['am 5.12. um 10:00 Uhr Abholung', 'Abholung', "$december5 10:00:00"],
    ['Abholung am 5.12 um 10', 'Abholung', "$december5 10:00:00"],
    ['Abholung 31.11. um 10:00', 'Abholung 31.11. um 10:00', null],
    ['5.12. 25 Uhr Abholung', '5.12. 25 Uhr Abholung', null],
    ['Preis 5.12', 'Preis 5.12', null],
    ['Abgabe 29.2.28', 'Abgabe', '2028-02-29 09:00:00'],
    ['Abgabe 29.2.27', 'Abgabe 29.2.27', null],
    ['Review version 2.3.4', 'Review version 2.3.4', null],
    ['Review version 1.8.27', 'Review version 1.8.27', null],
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

$october = new DateTimeImmutable('2026-10-01 11:00:00 Europe/Berlin');
foreach ([
    ['2.6', '2027-06-02', ''],
    ['2.6. 10 Uhr', '2027-06-02', '10:00'],
    ['2.12', '2026-12-02', ''],
    ['1.10 12', '2026-10-01', '12:00'],
    ['1.10 10', '2027-10-01', '10:00'],
    ['1.10.', '2027-10-01', ''],
    ['2.6.26', '2026-06-02', ''],
    ['2.6.2026', '2026-06-02', ''],
    ['29.2.', '2028-02-29', ''],
] as [$phrase, $date, $time]) {
    if (parse_date_tag($phrase, $october) !== ['date' => $date, 'time' => $time, 'rest' => '']) {
        throw new RuntimeException("Unexpected year for $phrase");
    }
}
if (parse_date_tag('31.4.', $october) !== null) {
    throw new RuntimeException('An invalid day and month must remain invalid when the year is omitted.');
}

$sundayTask = parse_todo_text('So um 12 Pfanne Bilder machen');
if ($sundayTask['title'] !== 'Pfanne Bilder machen' || $sundayTask['date'] !== $sunday || $sundayTask['time'] !== '12:00') {
    throw new RuntimeException('Telegram must extract the Sunday and time from the task.');
}

$licenseTask = parse_todo_text('1.8.27 bald führerschein tauschen');
if ($licenseTask['title'] !== 'bald führerschein tauschen' || $licenseTask['date'] !== '2027-08-01' || $licenseTask['time'] !== '') {
    throw new RuntimeException('Telegram must extract a date with a two-digit year.');
}

$pickup = parse_todo_text('Abholung 5.12 10 Uhr #Privat');
if ($pickup['title'] !== 'Abholung' || $pickup['date'] !== $december5 || $pickup['time'] !== '10:00' || $pickup['tags'] !== ['Privat']) {
    throw new RuntimeException('Telegram must use the full day, month, and time.');
}

$telegram = parse_todo_text('Rechnung bezahlen fr um 13 #Haushalt +Peter p1');
if ($telegram !== [
    'title' => 'Rechnung bezahlen', 'date' => $friday, 'time' => '13:00',
    'priority' => 1, 'emails' => ['Peter'], 'tags' => ['Haushalt'],
]) {
    throw new RuntimeException('Telegram date parsing must preserve its other shortcuts.');
}

echo "Date parsing checks passed.\n";
