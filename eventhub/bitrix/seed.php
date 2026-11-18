<?php

declare(strict_types=1);

use Bitrix\Iblock\ElementTable;
use Bitrix\Iblock\IblockTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Iblock\TypeTable;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const EVENTHUB_IBLOCK_TYPE = 'eventhub';

$_SERVER['DOCUMENT_ROOT'] = getcwd();
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);

require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

try {
    if (!Loader::includeModule('iblock')) {
        throw new RuntimeException('The Information Blocks module is required.');
    }

    $siteId = CSite::GetDefSite();
    if (!$siteId) {
        throw new RuntimeException('Bitrix has no default site.');
    }

    $connection = Application::getConnection();
    if (1 !== (int) $connection->queryScalar("SELECT GET_LOCK('eventhub:bitrix-seed', 15)")) {
        throw new RuntimeException('Could not lock EventHub fixture initialization.');
    }

    try {
        seedEventHub($siteId);
    } finally {
        $connection->queryScalar("SELECT RELEASE_LOCK('eventhub:bitrix-seed')");
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}

function seedEventHub(string $siteId): void
{
    if (!TypeTable::getByPrimary(EVENTHUB_IBLOCK_TYPE)->fetch()) {
        $type = new CIBlockType();
        if (!$type->Add([
            'ID' => EVENTHUB_IBLOCK_TYPE,
            'SECTIONS' => 'N',
            'LANG' => [
                'ru' => ['NAME' => 'EventHub', 'ELEMENT_NAME' => 'Элемент'],
                'en' => ['NAME' => 'EventHub', 'ELEMENT_NAME' => 'Item'],
            ],
        ])) {
            throw new RuntimeException('Cannot create the EventHub block type: '.$type->LAST_ERROR);
        }
    }

    $venues = ensureIblock($siteId, 'venues', 'Площадки', 200);
    $speakers = ensureIblock($siteId, 'speakers', 'Спикеры', 300);
    $events = ensureIblock($siteId, 'events', 'Мероприятия', 100);

    ensureProperties($venues, [
        ['CODE' => 'CITY', 'NAME' => 'Город', 'PROPERTY_TYPE' => 'S'],
        ['CODE' => 'ADDRESS', 'NAME' => 'Адрес', 'PROPERTY_TYPE' => 'S'],
        ['CODE' => 'TIMEZONE', 'NAME' => 'Часовой пояс (IANA)', 'PROPERTY_TYPE' => 'S', 'IS_REQUIRED' => 'Y'],
    ]);
    ensureProperties($speakers, [
        ['CODE' => 'ROLE', 'NAME' => 'Роль', 'PROPERTY_TYPE' => 'S'],
    ]);
    ensureProperties($events, [
        ['CODE' => 'TOPIC', 'NAME' => 'Тема', 'PROPERTY_TYPE' => 'S'],
        ['CODE' => 'ORGANIZER_ID', 'NAME' => 'Идентификатор организатора EventHub', 'PROPERTY_TYPE' => 'S'],
        ['CODE' => 'CAPACITY', 'NAME' => 'Вместимость', 'PROPERTY_TYPE' => 'N', 'IS_REQUIRED' => 'Y'],
        ['CODE' => 'PRICE_MINOR', 'NAME' => 'Цена в копейках (0 — бесплатно)', 'PROPERTY_TYPE' => 'N'],
        ['CODE' => 'STARTS_AT', 'NAME' => 'Начало (по времени площадки)', 'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'DateTime', 'IS_REQUIRED' => 'Y'],
        ['CODE' => 'REGISTRATION_OPENS_AT', 'NAME' => 'Открытие записи (по времени площадки)', 'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'DateTime'],
        ['CODE' => 'VENUE', 'NAME' => 'Площадка', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $venues, 'IS_REQUIRED' => 'Y'],
        ['CODE' => 'SPEAKERS', 'NAME' => 'Спикеры', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $speakers, 'MULTIPLE' => 'Y'],
        ['CODE' => 'PROGRAM', 'NAME' => 'Программа', 'PROPERTY_TYPE' => 'S', 'ROW_COUNT' => 4, 'COL_COUNT' => 60],
    ]);

    $venue = ensureElement($venues, 'demo-design-studio', 'Дизайн-студия EventHub', [
        'CITY' => 'Москва',
        'ADDRESS' => 'Демонстрационная площадка',
        'TIMEZONE' => 'Europe/Moscow',
    ]);
    $speaker = ensureElement($speakers, 'demo-anna-orlova', 'Анна Орлова', [
        'ROLE' => 'Продуктовый дизайнер',
    ], 'Ведущая практического воркшопа EventHub.');
    $eventId = ensureElement($events, 'demo-one-seat', 'Дизайн в работе', [
        'TOPIC' => 'Продуктовый дизайн',
        'CAPACITY' => 1,
        'STARTS_AT' => '19.12.2026 18:00:00',
        'REGISTRATION_OPENS_AT' => '16.11.2026 10:00:00',
        'VENUE' => $venue,
        'SPEAKERS' => [$speaker],
        'PROGRAM' => "Разбор задачи и макета.\nПрототипирование.\nПроверка сценария с участниками.",
    ], 'Разберём, как превратить макет в работающий продукт, и пройдём путь от идеи до первой проверки.');

    $paidEventId = ensureElement($events, 'demo-paid-one-seat', 'Дизайн в работе · платный воркшоп', [
        'TOPIC' => 'Продуктовый дизайн',
        'CAPACITY' => 1,
        'PRICE_MINOR' => 150000,
        'STARTS_AT' => '19.12.2026 18:00:00',
        'REGISTRATION_OPENS_AT' => '16.11.2026 10:00:00',
        'VENUE' => $venue,
        'SPEAKERS' => [$speaker],
        'PROGRAM' => "Разбор задачи и макета.\nПрототипирование.\nПроверка сценария с участниками.",
    ], 'Разберём, как превратить макет в работающий продукт, и пройдём путь от идеи до первой проверки.');

    $kazanVenue = ensureElement($venues, 'demo-kazan-studio', 'Демо-студия EventHub в Казани', [
        'CITY' => 'Казань',
        'ADDRESS' => 'Демонстрационная площадка',
        'TIMEZONE' => 'Europe/Moscow',
    ]);
    $kazanEventId = ensureElement($events, 'demo-interface-lab-kazan', 'Лаборатория интерфейсов', [
        'TOPIC' => 'UX-дизайн',
        'CAPACITY' => 28,
        'STARTS_AT' => '10.12.2026 18:30:00',
        'VENUE' => $kazanVenue,
        'SPEAKERS' => [$speaker],
        'ORGANIZER_ID' => 'organizer-workshops',
        'PROGRAM' => "Разберём экран регистрации.\nСоберём прототип.\nПроверим, где пользователи теряются.",
    ], 'Практикум для тех, кто хочет проверить прототип интерфейса на реальных сценариях.');

    $ekaterinburgVenue = ensureElement($venues, 'demo-ekaterinburg-studio', 'Демо-студия EventHub в Екатеринбурге', [
        'CITY' => 'Екатеринбург',
        'ADDRESS' => 'Демонстрационная площадка',
        'TIMEZONE' => 'Asia/Yekaterinburg',
    ]);
    $ekaterinburgEventId = ensureElement($events, 'demo-product-data-ekaterinburg', 'Данные для продуктовых решений', [
        'TOPIC' => 'Продуктовая аналитика',
        'CAPACITY' => 42,
        'STARTS_AT' => '12.12.2026 15:00:00',
        'VENUE' => $ekaterinburgVenue,
        'ORGANIZER_ID' => 'organizer-workshops',
        'PROGRAM' => "Выберем метрику продукта.\nРазберём воронку.\nСформулируем гипотезу для проверки.",
    ], 'Разберём на примере, как сделать вывод из продуктовых метрик и выбрать следующий эксперимент.');

    $systemsEventId = ensureElement($events, 'demo-design-systems-workshop', 'Дизайн-система на практике', [
        'TOPIC' => 'Дизайн-системы',
        'CAPACITY' => 24,
        'PRICE_MINOR' => 240000,
        'STARTS_AT' => '16.12.2026 19:00:00',
        'VENUE' => $venue,
        'SPEAKERS' => [$speaker],
        'ORGANIZER_ID' => 'organizer-workshops',
        'PROGRAM' => "Выделим повторяемые элементы интерфейса.\nСоберём библиотеку компонентов.\nПроверим её на двух экранах продукта.",
    ], 'Практикум по созданию дизайн-системы. Соберём компоненты, зададим правила их использования и проверим, как они работают в интерфейсе.');

    $discoveryEventId = ensureElement($events, 'demo-product-discovery-kazan', 'От интервью к продуктовой гипотезе', [
        'TOPIC' => 'Исследования',
        'CAPACITY' => 18,
        'PRICE_MINOR' => 190000,
        'STARTS_AT' => '22.12.2026 18:30:00',
        'VENUE' => $kazanVenue,
        'ORGANIZER_ID' => 'organizer-workshops',
        'PROGRAM' => "Разберём заметки из интервью.\nСгруппируем наблюдения и выделим проблемы.\nСформулируем гипотезу и способ её проверить.",
    ], 'Воркшоп для продуктовых команд. На примере интервью отберём наблюдения, сформулируем гипотезу и наметим первый эксперимент.');

    foreach ([$eventId => 'organizer-design', $paidEventId => 'organizer-workshops'] as $id => $organizer) {
        $property = CIBlockElement::GetProperty($events, $id, [], ['CODE' => 'ORGANIZER_ID'])->Fetch();
        if ('' === trim((string) ($property['VALUE'] ?? ''))) {
            CIBlockElement::SetPropertyValuesEx($id, $events, ['ORGANIZER_ID' => $organizer]);
        }
    }

    printf("EventHub blocks: events=%d, speakers=%d, venues=%d. Demo events: %d, %d, %d, %d, %d, %d.\n", $events, $speakers, $venues, $eventId, $paidEventId, $kazanEventId, $ekaterinburgEventId, $systemsEventId, $discoveryEventId);
}

function ensureIblock(string $siteId, string $code, string $name, int $sort): int
{
    $existing = IblockTable::getRow([
        'select' => ['ID'],
        'filter' => ['=IBLOCK_TYPE_ID' => EVENTHUB_IBLOCK_TYPE, '=CODE' => $code],
    ]);
    if ($existing) {
        return (int) $existing['ID'];
    }

    $iblock = new CIBlock();
    $id = $iblock->Add([
        'IBLOCK_TYPE_ID' => EVENTHUB_IBLOCK_TYPE,
        'CODE' => $code,
        'NAME' => $name,
        'SORT' => $sort,
        'LID' => [$siteId],
        'ACTIVE' => 'Y',
    ]);
    if (!$id) {
        throw new RuntimeException('Cannot create block '.$code.': '.$iblock->LAST_ERROR);
    }

    return (int) $id;
}

function ensureProperties(int $blockId, array $properties): void
{
    foreach ($properties as $index => $fields) {
        if (PropertyTable::getRow([
            'select' => ['ID'],
            'filter' => ['=IBLOCK_ID' => $blockId, '=CODE' => $fields['CODE']],
        ])) {
            continue;
        }

        $property = new CIBlockProperty();
        if (!$property->Add($fields + [
            'IBLOCK_ID' => $blockId,
            'ACTIVE' => 'Y',
            'SORT' => 100 + $index * 10,
        ])) {
            throw new RuntimeException('Cannot create property '.$fields['CODE'].': '.$property->LAST_ERROR);
        }
    }
}

function ensureElement(int $blockId, string $code, string $name, array $properties, string $description = ''): int
{
    $existing = ElementTable::getRow([
        'select' => ['ID'],
        'filter' => ['=IBLOCK_ID' => $blockId, '=CODE' => $code],
    ]);
    if ($existing) {
        return (int) $existing['ID'];
    }

    $element = new CIBlockElement();
    $id = $element->Add([
        'IBLOCK_ID' => $blockId,
        'CODE' => $code,
        'NAME' => $name,
        'ACTIVE' => 'Y',
        'DETAIL_TEXT' => $description,
        'DETAIL_TEXT_TYPE' => 'text',
        'PROPERTY_VALUES' => $properties,
    ]);
    if (!$id) {
        throw new RuntimeException('Cannot create element '.$code.': '.$element->LAST_ERROR);
    }

    return (int) $id;
}
