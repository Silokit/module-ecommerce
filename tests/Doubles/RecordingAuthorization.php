<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Doubles;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\Effect;
use SiloKit\Contracts\Policy\PolicyDecision;
use SiloKit\Contracts\Policy\PolicyRequest;

/** Allows what $allow lists ("ACTION resource_type"), records every request; Core's Authorizer is tested in module-core. */
final class RecordingAuthorization implements Authorization
{
    /** @var list<string> */
    public array $requests = [];

    /** @param list<string> $allow */
    public function __construct(public array $allow = ['CREATE escrow', 'RELEASE escrow', 'REFUND escrow'])
    {
    }

    public function authorize(PolicyRequest $request, bool $sensitive = false): PolicyDecision
    {
        $this->requests[] = "{$request->action} {$request->resourceType}" . ($sensitive ? ' (sensitive)' : '') . ' ' . json_encode($request->attributes);
        if (!\in_array("{$request->action} {$request->resourceType}", $this->allow, true)) {
            throw new SiloKitException(ErrorCode::PolicyDenied, 'Denied by Policy.');
        }

        return new PolicyDecision(Id::generate(IdType::Decision), Effect::Allow, ['test'], 'allowed');
    }
}
