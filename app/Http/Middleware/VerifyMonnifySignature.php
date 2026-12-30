<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Payments\Gateways\Monnify\MonnifyConfig;
use App\Payments\Gateways\Monnify\MonnifySignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyMonnifySignature
{
    public function __construct(private readonly MonnifyConfig $config)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $allowed = $this->config->allowedWebhookIps();

        if ($allowed !== [] && ! in_array((string) $request->ip(), $allowed, true)) {
            return response()->json(['message' => 'Invalid webhook source.'], 403);
        }

        $valid = MonnifySignature::matches(
            $request->getContent(),
            $this->config->secretKey(),
            (string) $request->header('monnify-signature', '')
        );

        if (! $valid) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        return $next($request);
    }
}
