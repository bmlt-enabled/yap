<?php

namespace Tests\Fakes\Rehearsal;

use Twilio\Http\Client as HttpClient;
use Twilio\Http\Response;

/** Records Twilio REST requests and answers each with a canned body. */
class RecordingTwilioHttp implements HttpClient
{
    /** @var list<array{method: string, url: string, data: array}> */
    public array $requests = [];

    /** @param list<array{0: int, 1: array}> $responses */
    public function __construct(public array $responses = [])
    {
    }

    public function request(
        string $method,
        string $url,
        array $params = [],
        array $data = [],
        array $headers = [],
        ?string $user = null,
        ?string $password = null,
        ?int $timeout = null,
        ?\Twilio\AuthStrategy\AuthStrategy $authStrategy = null
    ): Response {
        $this->requests[] = ['method' => $method, 'url' => $url, 'params' => $params, 'data' => $data];
        [$status, $body] = array_shift($this->responses) ?? [200, []];

        return new Response($status, json_encode($body));
    }
}
