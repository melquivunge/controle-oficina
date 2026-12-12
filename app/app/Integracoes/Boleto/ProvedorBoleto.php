<?php

namespace App\Integracoes\Boleto;

use App\Models\Boleto;

/** Contrato do emissor de boletos. Recusa definitiva = BoletoRecusado; qualquer outra exceção = resultado incerto. */
interface ProvedorBoleto
{
    public function nome(): string;

    /** Pede o registro. @return string código da cobrança no banco */
    public function emitir(Boleto $boleto): string;

    /** Código de uma cobrança já registrada com este "seu número", ou null se o banco confirmar que não existe. */
    public function buscar(Boleto $boleto): ?string;

    /**
     * Estado autoritativo no banco.
     *
     * @return array{situacao:string, seu_numero:?string, recebido_centavos:?int, origem:?string, data:?string, nosso_numero:?string, linha_digitavel:?string, codigo_barras:?string, copia_e_cola:?string}
     */
    public function consultar(string $codigo): array;

    public function cancelar(string $codigo, string $motivo): void;

    /** Conteúdo do PDF. */
    public function pdf(Boleto $boleto): string;
}
