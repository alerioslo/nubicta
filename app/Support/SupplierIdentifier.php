<?php

namespace App\Support;

final class SupplierIdentifier
{
    public static function normalize(?string $identifier): string
    {
        $identifier = mb_strtoupper(trim((string) $identifier), 'UTF-8');

        return preg_replace('/[^\p{L}\p{N}]/u', '', $identifier) ?? '';
    }
}
