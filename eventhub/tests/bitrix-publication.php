<?php

declare(strict_types=1);

// CLI-only helper for the local publication smoke test; never mount in the web root.
if ('cli' !== PHP_SAPI) {
    exit(1);
}
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('NOT_CHECK_PERMISSIONS', true);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
require '/opt/www/bitrix/modules/main/include/prolog_before.php';

if (!\Bitrix\Main\Loader::includeModule('iblock')) {
    throw new RuntimeException('The iblock module is unavailable.');
}
$block = \Bitrix\Iblock\IblockTable::getRow([
    'select' => ['ID'],
    'filter' => ['=IBLOCK_TYPE_ID' => 'eventhub', '=CODE' => 'events'],
]);
if (null === $block) {
    throw new RuntimeException('EventHub events infoblock is missing.');
}
$event = \Bitrix\Iblock\ElementTable::getRow([
    'select' => ['ID', 'ACTIVE'],
    'filter' => ['=IBLOCK_ID' => $block['ID'], '=CODE' => 'demo-one-seat'],
]);
if (null === $event) {
    throw new RuntimeException('The demo event is missing.');
}
$active = $argv[1] ?? 'status';
if (!in_array($active, ['status', 'Y', 'N'], true)) {
    throw new InvalidArgumentException('Expected status, Y or N.');
}
if ('status' !== $active && $active !== $event['ACTIVE']) {
    $editor = new CIBlockElement();
    if (!$editor->Update((int) $event['ID'], ['ACTIVE' => $active])) {
        throw new RuntimeException($editor->LAST_ERROR);
    }
    $event['ACTIVE'] = $active;
}
echo json_encode(['id' => (int) $event['ID'], 'active' => $event['ACTIVE']], JSON_THROW_ON_ERROR).PHP_EOL;
