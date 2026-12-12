<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Boleto com Pix (Banco Inter, 11/12/2026): saldo da OS ou parcela do combinado. Vários por OS; um ativo por parcela. */
return new class extends Migration
{
    public function up(): void
    {
        // Desligado por padrão: o proprietário libera cada unidade que recebe na conta do banco emissor.
        Schema::table('unidades', fn (Blueprint $t) => $t->boolean('emite_boleto')->default(false));

        Schema::create('boletos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ordem_id')->constrained('ordens')->restrictOnDelete();
            $t->foreignId('unidade_id')->constrained('unidades')->restrictOnDelete();
            $t->foreignId('orcamento_id')->constrained('orcamentos')->restrictOnDelete();
            $t->foreignId('parcela_id')->nullable()->constrained('parcelas_previstas')->restrictOnDelete();
            $t->string('provedor', 30);
            $t->string('seu_numero', 15)->nullable()->unique(); // identificação nossa no banco; base da busca que evita emissão em dobro
            $t->string('codigo_solicitacao', 64)->nullable()->unique();
            $t->bigInteger('valor_centavos');
            $t->date('vencimento');
            $t->decimal('multa_percentual', 5, 2);
            $t->decimal('juros_mensal_percentual', 5, 2);
            // criando → emitindo → aberto → pago | cancelando → cancelado | expirado | baixado (marcado no app do banco) | falha
            $t->string('status', 20)->default('criando');
            $t->text('pagador'); // cópia dos dados enviados ao banco (criptografada)
            $t->string('nosso_numero', 40)->nullable();
            $t->string('linha_digitavel', 60)->nullable();
            $t->string('codigo_barras', 60)->nullable();
            $t->text('copia_e_cola')->nullable();
            $t->bigInteger('recebido_centavos')->nullable(); // total no banco, com multa e juros
            $t->string('origem_recebimento', 20)->nullable(); // BOLETO | PIX
            $t->unsignedInteger('tentativas')->default(0);
            $t->text('erro')->nullable();
            $t->string('motivo_cancelamento', 300)->nullable();
            $t->timestampTz('consultado_em')->nullable();
            $t->foreignId('criado_por')->constrained('users')->restrictOnDelete();
            $t->timestampsTz();
            $t->index(['ordem_id', 'status']);
            $t->index(['status', 'consultado_em']);
        });
        DB::statement("ALTER TABLE boletos ADD CONSTRAINT boletos_valores CHECK (valor_centavos > 0 AND status IN ('criando','emitindo','aberto','pago','cancelando','cancelado','expirado','baixado','falha'))");
        DB::statement("CREATE UNIQUE INDEX boletos_um_por_parcela ON boletos (parcela_id) WHERE parcela_id IS NOT NULL AND status IN ('criando','emitindo','aberto','cancelando')");

        Schema::table('pagamentos', fn (Blueprint $t) => $t->foreignId('boleto_id')->nullable()->constrained('boletos')->restrictOnDelete());
        DB::statement('ALTER TABLE pagamentos DROP CONSTRAINT pagamentos_valores');
        DB::statement("ALTER TABLE pagamentos ADD CONSTRAINT pagamentos_valores CHECK (valor_centavos > 0 AND meio IN ('pix','pix_manual','dinheiro','cartao_externo','boleto') AND status IN ('confirmado','registrado','em_revisao'))");
        DB::statement('ALTER TABLE pagamentos DROP CONSTRAINT pagamentos_pix_do_provedor');
        // Pix e boleto só entram por confirmação do banco, nunca por registro manual.
        DB::statement("ALTER TABLE pagamentos ADD CONSTRAINT pagamentos_pix_do_provedor CHECK ((meio IN ('pix','boleto')) = (id_provedor IS NOT NULL) AND (meio NOT IN ('pix','boleto') OR registrado_por IS NULL))");
        Schema::table('fechamentos_caixa', fn (Blueprint $t) => $t->bigInteger('boleto_confirmado_centavos')->default(0));

        DB::statement('ALTER TABLE parcelas_previstas DROP CONSTRAINT parcelas_valores');
        DB::statement("ALTER TABLE parcelas_previstas ADD CONSTRAINT parcelas_valores CHECK (valor_centavos > 0 AND sequencia > 0 AND (meio_previsto IS NULL OR meio_previsto IN ('pix','dinheiro','cartao_externo','boleto')))");

        $this->tipoMensagem(fn (array $tipos) => [...$tipos, 'boleto']);

        Schema::create('simulador_boletos', function (Blueprint $t) {
            $t->string('codigo', 64)->primary();
            $t->string('seu_numero', 15)->unique();
            $t->bigInteger('valor_centavos');
            $t->string('situacao', 30);
            $t->bigInteger('recebido_centavos')->nullable();
            $t->timestampTz('situacao_em');
        });
    }

    public function down(): void
    {
        if (DB::table('boletos')->exists()) {
            throw new RuntimeException('Há boletos registrados: a reversão apagaria histórico financeiro.');
        }
        DB::table('message_deliveries')->where('tipo', 'boleto')->delete();
        $this->tipoMensagem(fn (array $tipos) => array_diff($tipos, ['boleto']));
        DB::table('parcelas_previstas')->where('meio_previsto', 'boleto')->update(['meio_previsto' => null]);
        DB::statement('ALTER TABLE parcelas_previstas DROP CONSTRAINT parcelas_valores');
        DB::statement("ALTER TABLE parcelas_previstas ADD CONSTRAINT parcelas_valores CHECK (valor_centavos > 0 AND sequencia > 0 AND (meio_previsto IS NULL OR meio_previsto IN ('pix','dinheiro','cartao_externo')))");
        DB::statement('ALTER TABLE pagamentos DROP CONSTRAINT pagamentos_pix_do_provedor');
        DB::statement("ALTER TABLE pagamentos ADD CONSTRAINT pagamentos_pix_do_provedor CHECK ((meio = 'pix') = (id_provedor IS NOT NULL) AND (meio <> 'pix' OR registrado_por IS NULL))");
        DB::statement('ALTER TABLE pagamentos DROP CONSTRAINT pagamentos_valores');
        DB::statement("ALTER TABLE pagamentos ADD CONSTRAINT pagamentos_valores CHECK (valor_centavos > 0 AND meio IN ('pix','pix_manual','dinheiro','cartao_externo') AND status IN ('confirmado','registrado','em_revisao'))");
        Schema::table('pagamentos', fn (Blueprint $t) => $t->dropConstrainedForeignId('boleto_id'));
        Schema::table('fechamentos_caixa', fn (Blueprint $t) => $t->dropColumn('boleto_confirmado_centavos'));
        Schema::dropIfExists('simulador_boletos');
        Schema::dropIfExists('boletos');
        Schema::table('unidades', fn (Blueprint $t) => $t->dropColumn('emite_boleto'));
    }

    /** Altera só a lista de tipos do CHECK atual (mesma técnica de 2026_10_31_000430). */
    private function tipoMensagem(callable $mudar): void
    {
        $def = DB::selectOne("SELECT pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conname = 'mensagens_valores' AND conrelid = 'message_deliveries'::regclass")?->d ?? '';
        $partes = preg_split('/\bstatus\b/', $def, 2);
        preg_match_all("/'([a-z0-9_]+)'/", $partes[0] ?? '', $t);
        preg_match_all("/'([a-z0-9_]+)'/", $partes[1] ?? '', $s);
        if (! $t[1] || ! $s[1]) {
            throw new RuntimeException('CHECK mensagens_valores não encontrado ou em formato inesperado.');
        }
        $lista = fn (array $v) => "'".implode("','", array_unique($v))."'";
        DB::statement('ALTER TABLE message_deliveries DROP CONSTRAINT mensagens_valores');
        DB::statement('ALTER TABLE message_deliveries ADD CONSTRAINT mensagens_valores CHECK (tipo IN ('.$lista($mudar($t[1])).') AND status IN ('.$lista($s[1]).'))');
    }
};
