<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;

/** Told, inside the funding transaction, that an escrow now holds verified money (orders become paid). */
interface FundingListener
{
    public function funded(WorkTransaction $tx, SiloContext $actor, string $escrowId): void;
}
