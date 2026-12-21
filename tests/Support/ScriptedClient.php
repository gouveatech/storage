<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** PSR-18 double: answers with a queue of prepared responses (or throws) and records every request. */
final class ScriptedClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @param list<ResponseInterface|\Throwable|callable(RequestInterface): ResponseInterface> $script */
    public function __construct(private array $script = [])
    {
    }

    public function queue(ResponseInterface|\Throwable|callable $next): void
    {
        $this->script[] = $next;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            return new Response(500, [], 'script exhausted');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if ($next instanceof ResponseInterface) {
            return $next;
        }

        return $next($request);
    }
}
