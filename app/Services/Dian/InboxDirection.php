<?php

namespace App\Services\Dian;

use RuntimeException;

class InboxDirection
{
    public function classify(array $document, string $companyNit): string
    {
        $company = $this->numericId($companyNit);
        $supplierId = trim((string) ($document['supplier']['nit'] ?? ''));
        $customerId = trim((string) ($document['customer']['nit'] ?? ''));
        $supplier = $this->numericId($supplierId);
        $customer = $this->numericId($customerId);
        if ($company === '') {
            throw new RuntimeException('Configura el NIT de la empresa antes de importar documentos DIAN.');
        }
        if ($supplierId === '' || $customerId === '') {
            throw new RuntimeException('El documento debe identificar al emisor y al adquiriente.');
        }
        if ($supplier === $company && $customer === $company) {
            throw new RuntimeException('No se puede determinar la bandeja: el emisor y el adquiriente coinciden con la empresa.');
        }
        if ($customer === $company) {
            return 'compras';
        }
        if ($supplier === $company) {
            if (! in_array([$document['document_class'] ?? null, $document['type_code'] ?? null], [
                ['FC', '01'], ['NC', '91'], ['ND', '92'], ['ND', ''],
            ], true)) {
                throw new RuntimeException('Este tipo de documento emitido no está soportado en la bandeja de ventas.');
            }

            return 'ventas';
        }

        throw new RuntimeException('El emisor y el adquiriente no corresponden a la empresa actual.');
    }

    private function numericId(string $value): string
    {
        return preg_match('/^[0-9.\s-]+$/', $value) ? preg_replace('/\D/', '', $value) : '';
    }
}
