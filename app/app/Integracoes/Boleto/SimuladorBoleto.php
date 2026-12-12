<?php

namespace App\Integracoes\Boleto;

use App\Models\Boleto;
use App\Support\Dinheiro;
use App\Support\Fuso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Banco SIMULADO: nenhum boleto real é registrado e o documento não tem valor. */
class SimuladorBoleto implements ProvedorBoleto
{
    public function nome(): string
    {
        return 'simulado';
    }

    public function emitir(Boleto $boleto): string
    {
        DB::table('simulador_boletos')->insert(['codigo' => $c = 'SIM-'.Str::uuid(), 'seu_numero' => $boleto->seu_numero,
            'valor_centavos' => $boleto->valor_centavos, 'situacao' => 'A_RECEBER', 'situacao_em' => now()]);

        return $c;
    }

    public function buscar(Boleto $boleto): ?string
    {
        return DB::table('simulador_boletos')->where('seu_numero', $boleto->seu_numero)->value('codigo');
    }

    public function consultar(string $codigo): array
    {
        $l = DB::table('simulador_boletos')->where('codigo', $codigo)->first() ?? throw new RuntimeException('Boleto inexistente no simulador.');

        return ['situacao' => $l->situacao, 'seu_numero' => $l->seu_numero, 'recebido_centavos' => $l->recebido_centavos === null ? null : (int) $l->recebido_centavos,
            'origem' => $l->situacao === 'RECEBIDO' ? 'BOLETO' : null, 'data' => Fuso::exibir(\Carbon\CarbonImmutable::parse($l->situacao_em), 'Y-m-d'), 'nosso_numero' => 'SIMULADO',
            'linha_digitavel' => 'SIMULACAO SEM VALOR '.$l->seu_numero, 'codigo_barras' => null, 'copia_e_cola' => 'SIMULACAO-SEM-VALOR|'.$l->seu_numero];
    }

    public function cancelar(string $codigo, string $motivo): void
    {
        DB::table('simulador_boletos')->where('codigo', $codigo)->where('situacao', 'A_RECEBER')->update(['situacao' => 'CANCELADO', 'situacao_em' => now()]);
    }

    public function simularPagamento(string $codigo, ?int $centavos = null): void
    {
        DB::table('simulador_boletos')->where('codigo', $codigo)->whereNot('situacao', 'RECEBIDO')
            ->update(['situacao' => 'RECEBIDO', 'recebido_centavos' => $centavos ?? DB::raw('valor_centavos'), 'situacao_em' => now()]);
    }

    /** PDF mínimo de uma página, só com ASCII. */
    public function pdf(Boleto $boleto): string
    {
        $linhas = ['BOLETO SIMULADO - SEM VALOR - NAO PAGAR', 'Numero: '.$boleto->seu_numero, 'Valor: '.Dinheiro::formatar($boleto->valor_centavos), 'Vencimento: '.$boleto->vencimento->format('d/m/Y')];
        $texto = 'BT /F1 14 Tf 50 780 Td 22 TL '.implode(' ', array_map(fn ($l) => "({$l}) Tj T*", $linhas)).' ET';
        $objetos = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Resources<</Font<</F1 5 0 R>>>>/Contents 4 0 R>>',
            '<</Length '.strlen($texto).">>stream\n{$texto}\nendstream", '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>'];
        $pdf = "%PDF-1.4\n";
        $pos = [];
        foreach ($objetos as $i => $o) {
            $pos[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj{$o}endobj\n";
        }
        $xref = strlen($pdf);

        return $pdf."xref\n0 6\n0000000000 65535 f \n".implode('', array_map(fn ($p) => sprintf("%010d 00000 n \n", $p), $pos))."trailer<</Size 6/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
