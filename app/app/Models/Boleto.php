<?php

namespace App\Models;

use App\Support\Fuso;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Boleto extends Model
{
    /** Ainda pode ser pago pelo cliente: reserva saldo e impede outro boleto da mesma parcela. */
    public const ATIVOS = ['criando', 'emitindo', 'aberto', 'cancelando'];

    protected $table = 'boletos';

    protected $guarded = ['id'];

    protected $hidden = ['pagador'];

    protected function casts(): array
    {
        return ['vencimento' => 'date', 'consultado_em' => 'datetime', 'pagador' => 'encrypted:array'];
    }

    public function ordem(): BelongsTo
    {
        return $this->belongsTo(Ordem::class);
    }

    public function parcela(): BelongsTo
    {
        return $this->belongsTo(ParcelaPrevista::class, 'parcela_id');
    }

    public function vencido(): bool
    {
        return $this->status === 'aberto' && $this->vencimento->format('Y-m-d') < Fuso::exibir(now(), 'Y-m-d');
    }

    public function rotuloStatus(): string
    {
        return $this->vencido() ? 'Vencido' : ['criando' => 'Registrando no banco', 'emitindo' => 'Registrando no banco', 'aberto' => 'Aguardando pagamento', 'pago' => 'Pago',
            'cancelando' => 'Cancelando no banco', 'cancelado' => 'Cancelado', 'expirado' => 'Expirado', 'baixado' => 'Baixado no app do banco', 'falha' => 'Não emitido'][$this->status];
    }
}
