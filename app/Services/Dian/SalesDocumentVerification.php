<?php

namespace App\Services\Dian;

class SalesDocumentVerification
{
    /** @return array{xml:string,response:string,message:string} */
    public function verify(string $key): array
    {
        return DianService::forCurrent()->verifyImportedDocument($key);
    }
}
