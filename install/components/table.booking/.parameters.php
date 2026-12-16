<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();
IncludeModuleLangFile(__FILE__);

$restaurants = [];
if (\Bitrix\Main\Loader::includeModule('restaurant.booking')) {
    $restaurants = array_column(\Restaurant\Booking\RestaurantService::list(true), 'LABEL', 'ID');
}

$arComponentParameters = array(
    'GROUPS' => array(
        
    ),
    'PARAMETERS' => array(
        'RESTAURANT_IDS' => [
            'PARENT' => 'BASE',
            'NAME' => GetMessage('RB_ADDRESS_LABEL'),
            'TYPE' => 'LIST',
            'MULTIPLE' => 'Y',
            'VALUES' => $restaurants,
            'DEFAULT' => ['1'],
        ],
        'SHOW_MAP' => [
			'PARENT' => 'VISUAL',
            "NAME" => GetMessage('PARAM_SHOW_MAP'),
            'TYPE' => 'CHECKBOX',
			'DEFAULT' => 'N',
		],
        'COMBINE_HALLS' => [
            'PARENT' => 'VISUAL',
            'NAME' => GetMessage('PARAM_COMBINE_HALLS'),
            'TYPE' => 'LIST',
            'VALUES' => [
                'INHERIT' => GetMessage('PARAM_COMBINE_INHERIT'),
                'Y' => GetMessage('PARAM_COMBINE_YES'),
                'N' => GetMessage('PARAM_COMBINE_NO'),
            ],
            'DEFAULT' => 'INHERIT',
        ]
    )
);
?>
