<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();
IncludeModuleLangFile(__FILE__);

$arComponentParameters = array(
    'GROUPS' => array(
        
    ),
    'PARAMETERS' => array(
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
