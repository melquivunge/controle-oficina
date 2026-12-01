<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * CEP → rua, bairro, cidade e UF (ViaCEP), para o formulário de endereço preencher sozinho (01/12/2026: cidade digitada
 * como "Bahia" e "Luiz" barrava a NF-e). Passa pelo servidor porque a CSP só deixa o navegador falar com o próprio site.
 * Falha vira 404 e o usuário digita à mão, como antes.
 */
class CepController extends Controller
{
    public function __invoke(string $cep)
    {
        $e = Cache::get("cep:{$cep}");
        if (! $e) {
            try {
                $j = Http::timeout(5)->connectTimeout(3)->acceptJson()->get("https://viacep.com.br/ws/{$cep}/json/")->json();
            } catch (\Throwable) {
                $j = null;
            }
            if (is_array($j) && empty($j['erro']) && ! empty($j['uf']) && ! empty($j['localidade'])) {
                $e = ['logradouro' => (string) ($j['logradouro'] ?? ''), 'bairro' => (string) ($j['bairro'] ?? ''), 'cidade' => $j['localidade'], 'uf' => $j['uf']];
                Cache::put("cep:{$cep}", $e, now()->addDays(30));
            }
        }

        return $e ? response()->json($e) : response()->json(['erro' => 'CEP não encontrado.'], 404);
    }
}
