<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Support\Affiliation;

final class SnapshotMobilePrivacy
{
    /** @param array<mixed> $snapshots @param list<string> $mobiles */
    public static function containsRawMobile(array $snapshots, array $mobiles): bool
    {
        $json = json_encode($snapshots, JSON_THROW_ON_ERROR);
        foreach ($mobiles as $mobile) {
            $digits = preg_replace('/\D+/', '', $mobile) ?? '';
            if (preg_match('/^09\d{9}$/', $digits) === 1) {
                $variants = [$digits, '63'.substr($digits, 1)];
            } elseif (preg_match('/^639\d{9}$/', $digits) === 1) {
                $variants = [$digits, '0'.substr($digits, 2)];
            } else {
                continue;
            }
            foreach ($variants as $variant) {
                if (str_contains($json, $variant)) {
                    return true;
                }
            }
        }

        return false;
    }
}
