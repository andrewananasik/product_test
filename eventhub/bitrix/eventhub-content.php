<?php

declare(strict_types=1);

use Bitrix\Iblock\ElementTable;
use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Loader;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$token = getenv('EVENTHUB_CONTENT_TOKEN');
if (!$token || !hash_equals('Bearer '.$token, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    http_response_code(401);
    echo '{"error":"unauthorized"}';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo '{"error":"method_not_allowed"}';
    exit;
}

$catalog = ($_GET['catalog'] ?? null) === '1';
$eventCode = $_GET['event'] ?? 'demo-one-seat';
if (!$catalog && (!is_string($eventCode) || !validEventCode($eventCode))) {
    http_response_code(400);
    echo '{"error":"invalid_event"}';
    exit;
}

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('NOT_CHECK_PERMISSIONS', true);
require __DIR__.'/bitrix/modules/main/include/prolog_before.php';

try {
    if (!Loader::includeModule('iblock')) {
        throw new RuntimeException('The Information Blocks module is required.');
    }

    $events = contentBlockId('events');
    $venues = contentBlockId('venues');
    $speakers = contentBlockId('speakers');
    $query = [
        'select' => ['ID', 'CODE', 'NAME', 'ACTIVE', 'DETAIL_TEXT', 'DETAIL_TEXT_TYPE'],
        'filter' => ['=IBLOCK_ID' => $events],
        'order' => ['ID' => 'ASC'],
    ];
    if ($catalog) {
        $rows = ElementTable::getList($query);
        $payload = ['events' => []];
        while ($event = $rows->fetch()) {
            if (!validEventCode((string) $event['CODE'])) {
                error_log('EventHub content export: Invalid code for element '.$event['ID']);
                continue;
            }
            try {
                $payload['events'][] = exportEvent($event, $events, $venues, $speakers);
            } catch (InvalidEventContent $error) {
                error_log('EventHub content export: '.$event['CODE'].' '.$error->getMessage());
                $payload['events'][] = [
                    'eventId' => $event['CODE'],
                    'published' => $event['ACTIVE'] === 'Y',
                    'organizerId' => organizerId(contentProperties($events, (int) $event['ID'])),
                    'contentUnavailable' => true,
                ];
            }
        }
    } else {
        $query['filter']['=CODE'] = $eventCode;
        $event = ElementTable::getRow($query);
        if (null === $event) {
            http_response_code(404);
            echo '{"error":"event_not_found"}';
            exit;
        }
        $payload = exportEvent($event, $events, $venues, $speakers);
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('EventHub content export: '.$error->getMessage());
    http_response_code(500);
    echo '{"error":"content_export_failed"}';
}

class InvalidEventContent extends RuntimeException {}

function validEventCode(string $code): bool
{
    return 1 === preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $code);
}

function organizerId(array $properties): ?string
{
    $id = trim((string) ($properties['ORGANIZER_ID'][0] ?? ''));

    return preg_match('/\A[a-z][a-z0-9_-]{0,99}\z/', $id) ? $id : null;
}

function exportEvent(array $event, int $events, int $venues, int $speakerBlock): array
{
    $properties = contentProperties($events, (int) $event['ID']);
    $venue = ElementTable::getRow([
        'select' => ['ID', 'NAME'],
        'filter' => ['=IBLOCK_ID' => $venues, '=ID' => (int) ($properties['VENUE'][0] ?? 0)],
    ]);
    if (null === $venue) {
        throw new InvalidEventContent('The event is missing a venue.');
    }

    $venueProperties = contentProperties($venues, (int) $venue['ID']);
    try {
        $timezone = new DateTimeZone($venueProperties['TIMEZONE'][0] ?? '');
    } catch (Exception $error) {
        throw new InvalidEventContent('The event has an invalid venue time zone.', previous: $error);
    }
    $openDate = $properties['REGISTRATION_OPENS_AT'][0] ?? '';
    $capacity = filter_var($properties['CAPACITY'][0] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 2147483647],
    ]);
    $price = filter_var($properties['PRICE_MINOR'][0] ?? 0, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 2147483647],
    ]);
    if (false === $capacity || false === $price) {
        throw new InvalidEventContent('The event has invalid capacity or price.');
    }

    $speakers = [];
    $speakerIds = array_map('intval', $properties['SPEAKERS'] ?? []);
    if ($speakerIds) {
        $rows = ElementTable::getList([
            'select' => ['NAME'],
            'filter' => ['=IBLOCK_ID' => $speakerBlock, '=ACTIVE' => 'Y', '@ID' => $speakerIds],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ]);
        while ($speaker = $rows->fetch()) {
            $speakers[] = $speaker['NAME'];
        }
    }

    $description = (string) $event['DETAIL_TEXT'];
    if ($event['DETAIL_TEXT_TYPE'] === 'html') {
        $description = trim(html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    return [
        'eventId' => $event['CODE'],
        'organizerId' => organizerId($properties),
        'title' => $event['NAME'],
        'description' => $description,
        'topic' => $properties['TOPIC'][0] ?? '',
        'program' => $properties['PROGRAM'][0] ?? '',
        'venue' => [
            'name' => $venue['NAME'],
            'city' => $venueProperties['CITY'][0] ?? '',
            'address' => $venueProperties['ADDRESS'][0] ?? '',
        ],
        'speakers' => $speakers,
        'timeZone' => $timezone->getName(),
        'startsAt' => contentDate($properties['STARTS_AT'][0] ?? '', $timezone),
        'registrationOpensAt' => $openDate === '' ? null : contentDate($openDate, $timezone),
        'capacity' => $capacity,
        'priceMinor' => $price,
        'published' => $event['ACTIVE'] === 'Y',
    ];
}

function contentBlockId(string $code): int
{
    $block = IblockTable::getRow([
        'select' => ['ID'],
        'filter' => ['=IBLOCK_TYPE_ID' => 'eventhub', '=CODE' => $code],
    ]);
    if (null === $block) {
        throw new RuntimeException('Missing EventHub infoblock: '.$code);
    }

    return (int) $block['ID'];
}

function contentProperties(int $blockId, int $elementId): array
{
    $properties = [];
    $rows = CIBlockElement::GetProperty($blockId, $elementId);
    while ($row = $rows->Fetch()) {
        if (null !== $row['VALUE'] && '' !== $row['VALUE'] && false !== $row['VALUE']) {
            $properties[$row['CODE']][] = (string) $row['VALUE'];
        }
    }

    return $properties;
}

function contentDate(string $value, DateTimeZone $timezone): string
{
    $date = DateTimeImmutable::createFromFormat('!d.m.Y H:i:s', $value, $timezone);
    if (false === $date || $date->format('d.m.Y H:i:s') !== $value) {
        throw new InvalidEventContent('The event has an invalid date.');
    }

    return $date->format(DATE_ATOM);
}
