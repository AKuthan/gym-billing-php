<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Webhooks\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyGatewaySignature
{
    public function __construct(private readonly WebhookSignature $signature) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Verify the raw body, byte for byte, before anything parses it.
        $this->signature->verify($request->getContent(), $request->headers->get(WebhookSignature::HEADER));

        return $next($request);
    }
}
