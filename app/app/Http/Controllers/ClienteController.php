<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Ordem;
use App\Models\Veiculo;
use App\Services\Auditoria;
use App\Services\UnificacaoClientes;
use App\Support\Endereco;
use App\Support\Normaliza;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Cadastro único da rede; o histórico exibido respeita as unidades visíveis ao usuário. */
class ClienteController extends Controller
{
    public function index(Request $request)
    {
        $busca = trim((string) ($request->validate(['busca' => ['nullable', 'string', 'max:100']])['busca'] ?? ''));
        $user = $request->user();
        $visiveis = fn ($q) => $q->visiveisPara($user);
        $clientes = Cliente::ativos()->with('veiculos')
            ->withCount(['ordens' => $visiveis])->withMax(['ordens' => $visiveis], 'entrada_em')
            // Sem busca: atendidos nas unidades do usuário + cadastros ainda sem atendimento (importados do sistema antigo
            // ou cadastrados em "Novo cliente", 09/11/2026). Com busca: cadastro da rede (evita duplicar na entrada).
            ->when($busca === '', fn ($q) => $q->where(fn ($q) => $q->whereHas('ordens', $visiveis)->orWhereDoesntHave('ordens'))
                ->orderByRaw('ordens_max_entrada_em desc nulls last')->orderBy('nome'), fn ($q) => $q->buscar($busca)->orderBy('nome'))
            ->paginate(24)->withQueryString();

        return view('clientes.index', compact('clientes', 'busca'));
    }

    /**
     * OS do sistema antigo (só leitura, 09/11/2026) com serviços e peças, mais recentes primeiro.
     *
     * @return Collection<int, array{os: array, itens: list<array>, placa: ?string}>
     */
    private static function historicoAntigo(Cliente $cliente): Collection
    {
        $linhas = DB::table('legado_registros')->where('cliente_id', $cliente->id)->whereIn('tabela', ['TBL_OS', 'TBL_SERVICO', 'TBL_PECA'])
            ->get(['tabela', 'grupo', 'veiculo_id', 'dados']);
        $placas = Veiculo::whereIn('id', $linhas->pluck('veiculo_id')->filter()->unique())->get()->keyBy('id');
        $itens = $linhas->where('tabela', '!=', 'TBL_OS')->groupBy('grupo');

        return $linhas->where('tabela', 'TBL_OS')->map(fn ($l) => [
            'os' => json_decode($l->dados, true),
            'placa' => $placas[$l->veiculo_id] ?? null,
            'itens' => ($itens[$l->grupo] ?? collect())->map(fn ($i) => ['tipo' => $i->tabela === 'TBL_PECA' ? 'Peça' : 'Serviço'] + json_decode($i->dados, true))->values()->all(),
        ])->sortByDesc(fn ($h) => ($h['os']['DATAIN'] ?? '').str_pad((string) ($h['os']['CODIGO'] ?? ''), 10, '0', STR_PAD_LEFT))->values();
    }

    public function create()
    {
        return view('clientes.novo');
    }

    /** Cadastro só do cliente (sem OS), 09/11/2026. Telefone repetido pede confirmação (família/empresa); placa nunca duplica. */
    public function store(Request $request)
    {
        $request->merge(['telefone' => Normaliza::telefone($request->input('telefone')), 'placa' => Normaliza::placa($request->input('placa')),
            'documento' => preg_replace('/\D/', '', (string) $request->input('documento')), 'chassi' => Normaliza::chassi($request->input('chassi')),
            'inscricao_estadual' => preg_replace('/\D/', '', (string) $request->input('inscricao_estadual'))]);
        $comEndereco = $request->user()->can('ver_contato_cliente') && $request->hasAny(Endereco::CAMPOS);
        if ($comEndereco) {
            $request->merge(Endereco::normalizar($request->all()));
        }
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:150'],
            'telefone' => ['required', 'regex:/^\d{10,11}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'documento' => ['nullable', 'regex:/^(\d{11}|\d{14})$/'],
            'inscricao_estadual' => ['nullable', 'regex:/^\d{2,14}$/'],
            'observacoes' => ['nullable', 'string', 'max:2000'],
            'placa' => ['nullable', 'regex:'.Normaliza::REGEX_PLACA, Rule::unique('veiculos', 'placa')],
            'marca' => ['nullable', 'string', 'max:40'], 'modelo' => ['nullable', 'string', 'max:80'],
            'ano' => ['nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)], 'cor' => ['nullable', 'string', 'max:30'],
            'chassi' => ['nullable', 'regex:'.Normaliza::REGEX_CHASSI, Rule::unique('veiculos', 'chassi')],
        ] + ($comEndereco ? Endereco::regras() : []), [
            'telefone.regex' => 'Informe o telefone com DDD (10 ou 11 dígitos).', 'documento.regex' => 'CPF (11 dígitos) ou CNPJ (14 dígitos).',
            'placa.regex' => 'Placa inválida (ex.: ABC1D23).', 'placa.unique' => 'Esta placa já está cadastrada. Busque pela placa em Clientes.',
            'chassi.regex' => 'Chassi: os 17 caracteres ou só o final (mínimo 6), sem I, O ou Q.', 'chassi.unique' => 'Este chassi já está cadastrado em outro veículo.',
        ] + Endereco::MENSAGENS, Endereco::atributos());
        $mesmoTelefone = Cliente::ativos()->where('telefone', $dados['telefone'])->first();
        if ($mesmoTelefone && ! $request->boolean('confirmar_telefone')) {
            throw ValidationException::withMessages(['telefone' => "Este telefone já é de “{$mesmoTelefone->nome}”. Se for outra pessoa com o mesmo número, marque a confirmação."])
                ->redirectTo($request->boolean('para_nota') ? route('notas-avulsas.create', ['novo' => 1]) : route('clientes.create'));
        }
        $cliente = DB::transaction(function () use ($dados) {
            $c = new Cliente(collect($dados)->only(['nome', 'telefone', 'email', 'observacoes', ...Endereco::CAMPOS])->all());
            $c->documento = $dados['documento'] ?: null;
            $c->inscricao_estadual = ($dados['inscricao_estadual'] ?? null) ?: null;
            $c->save();
            Auditoria::registrar('cliente_criado', $c, depois: $c->only(['nome', 'telefone']));
            if (! empty($dados['placa'])) {
                $v = new Veiculo(['placa' => $dados['placa'], 'marca' => $dados['marca'] ?? null, 'modelo' => $dados['modelo'] ?? null,
                    'ano' => $dados['ano'] ?? null, 'cor' => $dados['cor'] ?? null, 'chassi' => ($dados['chassi'] ?? null) ?: null]);
                $v->cliente_id = $c->id;
                $v->save();
                Auditoria::registrar('veiculo_criado', $v, depois: ['placa' => $v->placa, 'cliente_id' => $c->id]);
            }

            return $c;
        });

        // Cadastro feito de dentro da nota avulsa (19/11/2026): volta para a nota com o cliente escolhido.
        return $request->boolean('para_nota') && $request->user()->can('cobrar')
            ? redirect()->route('notas-avulsas.create', ['cliente' => $cliente->id])->with('sucesso', 'Cliente cadastrado. Agora preencha a nota.')
            : redirect()->route('clientes.show', $cliente)->with('sucesso', 'Cliente cadastrado.');
    }

    /**
     * Completa os dados que a nota fiscal exige (CPF/CNPJ, IE e endereço) direto da tela da nota e volta para ela (19/11/2026).
     * Endereço completo é exigido por inteiro: a NF-e de peças recusa sem rua, bairro, cidade, UF e CEP.
     */
    public function dadosNota(Request $request, Cliente $cliente)
    {
        abort_unless($request->user()->can('ver_contato_cliente'), 403);
        $request->merge(Endereco::normalizar($request->all()) + ['documento' => preg_replace('/\D/', '', (string) $request->input('documento')),
            'inscricao_estadual' => preg_replace('/\D/', '', (string) $request->input('inscricao_estadual'))]);
        $exigir = fn (array $r) => array_map(fn ($regra) => ['required', ...array_diff($regra, ['nullable'])], $r);
        $dados = $request->validate(['documento' => ['required', 'regex:/^(\d{11}|\d{14})$/'], 'inscricao_estadual' => ['nullable', 'regex:/^\d{2,14}$/']]
            + $exigir(array_intersect_key(Endereco::regras(), array_flip(['cep', 'logradouro', 'bairro', 'cidade', 'uf']))) + Endereco::regras(),
            ['documento.regex' => 'CPF (11 dígitos) ou CNPJ (14 dígitos).', 'inscricao_estadual.regex' => 'Inscrição estadual: só números (2 a 14).'] + Endereco::MENSAGENS,
            ['documento' => 'CPF ou CNPJ', 'inscricao_estadual' => 'inscrição estadual'] + Endereco::atributos());
        // A NF-e exige o município na tabela do IBGE; salvar outro nome deixava o mesmo aviso na tela (01/12/2026, cidade "Bahia").
        if (strtoupper($dados['uf']) !== 'DF' && ! \App\Support\Municipios::codigo($dados['uf'], $dados['cidade'])) {
            throw ValidationException::withMessages(['cidade' => 'Não encontrei a cidade "'.$dados['cidade'].'" em '.strtoupper($dados['uf'])
                .'. Escreva o nome da cidade (por exemplo, Luís Eduardo Magalhães), não o do estado.']);
        }
        DB::transaction(function () use ($cliente, $dados) {
            $antes = $cliente->only(Endereco::CAMPOS);
            $cliente->documento = $dados['documento'];
            $cliente->inscricao_estadual = ($dados['inscricao_estadual'] ?? null) ?: null;
            $cliente->update(collect($dados)->only(Endereco::CAMPOS)->all());
            Auditoria::registrar('cliente_alterado', $cliente, $antes, $cliente->only(Endereco::CAMPOS) + ['documento' => 'informado', 'inscricao_estadual' => $cliente->inscricao_estadual ? 'informada' : null]);
        });

        return redirect()->to(strtok(url()->previous(), '#').'#fiscal')->with('sucesso', 'Dados do cliente salvos. Agora é só emitir a nota.');
    }

    public function show(Request $request, Cliente $cliente)
    {
        if ($cliente->mesclado_em_id) {
            return redirect()->route('clientes.show', $cliente->mesclado_em_id)->with('sucesso', 'Este cadastro foi unificado com o atual.');
        }
        $cliente->load('veiculos');

        return view('clientes.show', [
            'cliente' => $cliente,
            'historicoAntigo' => self::historicoAntigo($cliente),
            'ordens' => Ordem::visiveisPara($request->user())->with('veiculo', 'unidade')->where('cliente_id', $cliente->id)->orderByDesc('entrada_em')->limit(100)->get(),
            // Sem telefone (importados do sistema antigo): não sugere todos os sem telefone como duplicados.
            // Mesmo telefone ou mesmo nome (sem acento/maiúsculas/espaços extras); sem telefone, só pelo nome.
            'possiveisDuplicados' => Cliente::ativos()->whereKeyNot($cliente->id)->where(fn ($q) => $q
                ->when($cliente->telefone !== '', fn ($q) => $q->orWhere('telefone', $cliente->telefone))
                ->orWhereRaw("oficina_chave_nome(regexp_replace(trim(nome), '\\s+', ' ', 'g')) = oficina_chave_nome(regexp_replace(trim(?), '\\s+', ' ', 'g'))", [$cliente->nome]))->limit(20)->get(),
        ]);
    }

    public function update(Request $request, Cliente $cliente)
    {
        abort_if($cliente->mesclado_em_id, 404);
        // Cadastro é da rede, mas a alteração (ex.: telefone que recebe links) cabe a quem atende o cliente.
        // Sem nenhum atendimento ainda (importado/cadastrado direto): qualquer um que registra entrada pode completar o cadastro.
        abort_unless($request->user()->visaoGlobal() || ! $cliente->ordens()->exists() || Ordem::visiveisPara($request->user())->where('cliente_id', $cliente->id)->exists(), 403);
        $request->merge(['telefone' => Normaliza::telefone($request->input('telefone'))]);
        // Endereço só entra para quem vê contato do cliente (mecânico nunca); sem a permissão, os campos são ignorados.
        $comEndereco = $request->user()->can('ver_contato_cliente') && $request->hasAny(Endereco::CAMPOS);
        if ($comEndereco) {
            $request->merge(Endereco::normalizar($request->all()));
        }
        $comDocumento = $request->user()->can('ver_contato_cliente') && $request->has('documento');
        if ($comDocumento) {
            $request->merge(['documento' => preg_replace('/\D/', '', (string) $request->input('documento')), 'inscricao_estadual' => preg_replace('/\D/', '', (string) $request->input('inscricao_estadual'))]);
            $request->validate(['documento' => ['nullable', 'regex:/^(\d{11}|\d{14})$/'], 'inscricao_estadual' => ['nullable', 'regex:/^\d{2,14}$/']],
                ['documento.regex' => 'CPF (11 dígitos) ou CNPJ (14 dígitos).', 'inscricao_estadual.regex' => 'Inscrição estadual: só números (2 a 14).']);
        }
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:150'],
            'telefone' => ['required', 'regex:/^\d{10,11}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'observacoes' => ['nullable', 'string', 'max:2000'],
        ] + ($comEndereco ? Endereco::regras() : []), ['telefone.regex' => 'Informe o telefone com DDD (10 ou 11 dígitos).'] + Endereco::MENSAGENS, Endereco::atributos());

        DB::transaction(function () use ($cliente, $dados, $comDocumento, $request) {
            $antes = $cliente->only(array_keys($dados));
            if ($comDocumento) {
                $cliente->documento = $request->input('documento') ?: null; // fora do fillable; não vai para a auditoria em claro
                if ($request->has('inscricao_estadual')) {
                    $cliente->inscricao_estadual = $request->input('inscricao_estadual') ?: null;
                }
            }
            $cliente->update($dados);
            Auditoria::registrar('cliente_alterado', $cliente, $antes, $cliente->only(array_keys($dados)));
        });

        return back()->with('sucesso', 'Cadastro atualizado.');
    }

    /** Unifica duplicado no cadastro atual sem apagar atendimentos: ordens e veículos são transferidos. */
    public function mesclar(Request $request, Cliente $cliente)
    {
        $this->authorize('mesclar_clientes');
        $dados = $request->validate(['duplicado_id' => ['required', 'integer'], 'motivo' => ['required', 'string', 'min:5', 'max:500']], [], ['motivo' => 'motivo']);
        app(UnificacaoClientes::class)->unificar($cliente, Cliente::findOrFail($dados['duplicado_id']), $request->user(), $dados['motivo']);

        return back()->with('sucesso', 'Cadastros unificados. Atendimentos, veículos, histórico antigo e dados do outro cadastro foram mantidos nesta ficha.');
    }
}
