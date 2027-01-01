<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use InvalidArgumentException;

/** Synthetic MMDB v2. Both the tree and the country values are invented for these tests. */
final class CountryDatabase
{
    public static function bytes(string $code = 'JP', bool $nested = false): string
    {
        $str = static function (string $s): string {
            $length = strlen($s);
            if ($length > 29 + 255) {
                throw new InvalidArgumentException('String exceeds the fixture encoding limit.');
            }

            return ($length < 29 ? chr(0x40 + $length) : "\x5d".chr($length - 29)).$s;
        };
        $row = static fn (string $value): string => $nested
            ? "\xe1".$str('country')."\xe1".$str('iso_code').$str($value)
            : "\xe1".$str('country_code').$str($value);

        // A chain of zero bits. ::/101 maps to CL. All other addresses use the second record.
        $count = 101;
        $first = $count + 16;
        $second = $first + strlen($row('CL'));
        $tree = '';
        for ($i = 1; $i <= $count; $i++) {
            $tree .= pack('nCnC', 0, $i === $count ? $first : $i, 0, $second);
        }

        return $tree.str_repeat("\0", 16).$row('CL').$row($code)."\xab\xcd\xefMaxMind.com"
            ."\xe9".$str('node_count')."\xc1".chr($count)
            .$str('record_size')."\xa1\x18".$str('ip_version')."\xa1\x06"
            .$str('database_type').$str($nested ? 'Example' : 'iplocate ip-to-country-20260101.mmdb')
            .$str('binary_format_major_version')."\xa1\x02"
            .$str('binary_format_minor_version')."\xa1\x00"
            .$str('build_epoch')."\x04\x02".pack('N', 1767225600)
            .$str('languages')."\x01\x04".$str('en')
            .$str('description')."\xe1".$str('en').$str('Synthetic data');
    }
}
