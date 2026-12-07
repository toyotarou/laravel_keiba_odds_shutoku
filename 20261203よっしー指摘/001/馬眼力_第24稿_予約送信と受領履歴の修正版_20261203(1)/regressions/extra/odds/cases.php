<?php
// [raw JSON placed at fuku_min, expected price in the admitted source, rejection code].
return [
    'native exponent' => ['13e-1','1.3',null],
    'inexact native exponent' => ['130000000000000001E-17','1.30000000000000001',null],
    '128 token digits' => ['1.3'.str_repeat('0',126),'1.3',null],
    '129 token digits with trailing zeros' => ['1.3'.str_repeat('0',127),'1.2','JSON_TOO_MANY_DIGITS'],
    '129 nonzero token digits' => ['1.'.str_repeat('2',128),'1.2','JSON_TOO_MANY_DIGITS'],
    'exponent too large' => ['1e309','1.2','JSON_EXPONENT_RANGE'],
    'exponent too small' => ['1e-309','1.2','JSON_EXPONENT_RANGE'],
    'expanded quote scale too long' => ['1e-129','1.2','ODDS_PRECISION_EXCEEDED'],
    'expanded quote integer too long' => ['1e128','1.2','ODDS_PRECISION_EXCEEDED'],
    'quoted redundant zeros' => ['"1.3'.str_repeat('0',135).'"','1.3',null],
    'quoted exponent' => ['"13e-1"',null,null],
    'list' => ['[1.3]',null,null],
    'object' => ['{"v":1.3}',null,null],
    'boolean' => ['true',null,null],
    'null' => ['null',null,null],
];
