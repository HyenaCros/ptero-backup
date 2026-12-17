<?php

function tarData(string $name, string $type = '0'): string
{
    $header = str_repeat("\0", 512);
    foreach ([0 => $name, 100 => '0000644', 124 => '00000000003', 148 => '        ', 156 => $type] as $at => $value) {
        $header = substr_replace($header, $value, $at, strlen($value));
    }
    $header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header))), 148, 8);

    return gzencode($header.'abc'.str_repeat("\0", 1533));
}
