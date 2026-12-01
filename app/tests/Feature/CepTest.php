<?php

namespace Tests\Feature;

use App\Enums\Papel;
use App\Support\Municipios;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 01/12/2026: CEP preenche cidade/UF (ViaCEP pelo servidor); a cidade devolvida existe na tabela do IBGE da NF-e. */
class CepTest extends TestCase
{
    public function test_cep_devolve_endereco_e_falha_vira_404(): void
    {
        Http::fake([
            'viacep.com.br/ws/47862130/*' => Http::response(['cep' => '47862-130', 'logradouro' => 'Rua Buritis', 'bairro' => 'Jardim das Acácias', 'localidade' => 'Luís Eduardo Magalhães', 'uf' => 'BA']),
            'viacep.com.br/ws/99999999/*' => Http::response(['erro' => 'true']),
            'viacep.com.br/*' => Http::response('', 500),
        ]);
        $this->get('/cep/47862130')->assertRedirect(); // só logado
        $u = $this->usuario(Papel::Recepcao);
        $this->entrarComo($u)->getJson('/cep/47862130')->assertOk()
            ->assertExactJson(['logradouro' => 'Rua Buritis', 'bairro' => 'Jardim das Acácias', 'cidade' => 'Luís Eduardo Magalhães', 'uf' => 'BA']);
        $this->assertNotNull(Municipios::codigo('BA', 'Luís Eduardo Magalhães'));
        $this->entrarComo($u)->getJson('/cep/47862130')->assertOk(); // cache: sem nova chamada
        Http::assertSentCount(1);
        $this->entrarComo($u)->getJson('/cep/99999999')->assertNotFound();
        $this->entrarComo($u)->getJson('/cep/11111111')->assertNotFound();
        $this->entrarComo($u)->getJson('/cep/123')->assertNotFound();
    }
}
