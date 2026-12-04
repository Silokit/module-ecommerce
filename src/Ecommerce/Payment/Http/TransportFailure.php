<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment\Http;

/** No response arrived. The message never carries request headers or bodies (keys, account numbers). */
final class TransportFailure extends \RuntimeException
{
}
