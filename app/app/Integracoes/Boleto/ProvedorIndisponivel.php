<?php

namespace App\Integracoes\Boleto;

use App\Models\Boleto;

/** Modo real sem banco configurado: recusa explícita, nunca sucesso simulado. */
class ProvedorIndisponivel implements ProvedorBoleto
{
    public function nome(): string
    {
        return 'indisponivel';
    }

    public function emitir(Boleto $boleto): string
    {
        throw $this->erro();
    }

    public function buscar(Boleto $boleto): ?string
    {
        throw $this->erro();
    }

    public function consultar(string $codigo): array
    {
        throw $this->erro();
    }

    public function cancelar(string $codigo, string $motivo): void
    {
        throw $this->erro();
    }

    public function pdf(Boleto $boleto): string
    {
        throw $this->erro();
    }

    private function erro(): BoletoRecusado
    {
        return new BoletoRecusado('Emissão de boleto não configurada neste ambiente.');
    }
}
