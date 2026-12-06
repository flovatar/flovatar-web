<?php

namespace App\Services\SolanaIslands;

use RuntimeException;

/** A JSON-RPC error answer (e.g. a failed simulation / preflight); `data` carries the logs when the node sends them. */
class RpcError extends RuntimeException
{
    public $data = null;

    public int $rpcCode = 0;
}
