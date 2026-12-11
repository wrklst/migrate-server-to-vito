<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class EnsureLocalRequest
{
    /**
     * This tool has no login and holds API keys that can wipe servers, so it only answers requests that
     * come from this machine and are addressed to the local Herd domain. Anything that went through a
     * tunnel or proxy is turned away.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $isLoopback = IpUtils::checkIp((string) $request->server('REMOTE_ADDR'), ['127.0.0.0/8', '::1']);
        $isLocalHost = strtolower($request->getHost()) === strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        $isForwarded = collect(['Forwarded', 'X-Forwarded-For', 'X-Forwarded-Host', 'X-Real-IP', 'X-Original-Host'])
            ->contains(fn (string $header) => $request->headers->has($header));

        abort_unless($isLoopback && $isLocalHost && ! $isForwarded, 403, 'This tool is only available on this machine.');

        return $next($request);
    }
}
