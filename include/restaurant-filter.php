<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || count($restaurants) < 2) {
    return;
}

IncludeModuleLangFile(__FILE__);
$config['restaurantFilter'] = [
    'selected' => $restaurantId,
    'label' => GetMessage('RB_ADDRESS'),
    'options' => [0 => GetMessage('RB_ALL_ADDRESSES')] + array_column($restaurants, 'LABEL', 'ID'),
];
