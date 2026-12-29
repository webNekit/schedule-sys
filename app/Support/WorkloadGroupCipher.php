<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Group;

final class WorkloadGroupCipher
{
    /**
     * @return list<string>
     */
    public static function candidates(string $cipher): array
    {
        $cipher = trim($cipher);
        if ($cipher === '') {
            return [];
        }

        $noStar = str_replace('*', '', $cipher);
        $out = [];
        foreach ([$cipher, $noStar] as $value) {
            if ($value !== '' && ! in_array($value, $out, true)) {
                $out[] = $value;
            }
        }

        if (preg_match('/^(.+)-П$/iu', $noStar, $m) === 1) {
            $base = $m[1];
            if (! in_array($base, $out, true)) {
                $out[] = $base;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, Group>  $groupsByName
     */
    public static function resolve(string $cipher, array $groupsByName): ?Group
    {
        $lowerMap = null;
        foreach (self::candidates($cipher) as $candidate) {
            if (isset($groupsByName[$candidate])) {
                return $groupsByName[$candidate];
            }
            if ($lowerMap === null) {
                $lowerMap = [];
                foreach ($groupsByName as $name => $group) {
                    $lowerMap[mb_strtolower($name)][] = $group;
                }
            }
            $hits = $lowerMap[mb_strtolower($candidate)] ?? [];
            if ($hits !== []) {
                return count($hits) === 1 ? $hits[0] : null;
            }
        }

        return null;
    }
}
