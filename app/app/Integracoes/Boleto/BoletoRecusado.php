<?php

namespace App\Integracoes\Boleto;

use RuntimeException;

/** O banco recusou o pedido de forma definitiva (dados inválidos ou falta de permissão): nada foi registrado. */
class BoletoRecusado extends RuntimeException {}
