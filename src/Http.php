<?php

declare(strict_types=1);

namespace Kinetis\RevoltHttpClient;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Kinetis\RevoltHttpClient\Exception\HttpFailure;
use Kinetis\RevoltHttpClient\Exception\HttpRequestException;
use Revolt\EventLoop;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * An HTTP client for application code: verbs that take arrays and return
 * a {@see HttpResponse}, over a transport that suspends the calling
 * Fiber instead of blocking the process.
 *
 *     $orders = $http->withBaseUrl('https://api.example.com')
 *         ->withToken($apiKey)
 *         ->get('/orders', ['status' => 'open'])
 *         ->throw()
 *         ->json();
 *
 * With no argument it uses {@see AmpHttpClientFactory}'s transport and
 * autowires with nothing to register; under a persistent worker register
 * a configured instance instead, so one connection pool outlives the
 * request. Every `with*` method returns a new instance; a
 * {@see CookieJar} given to one is the only state clients share.
 *
 * {@link https://kinetis.dev/docs/revolt-http-client.html} states what
 * this client guarantees. An injected transport is the caller's to hold
 * to the same contract: one wire attempt per request, and no credentials
 * or base URI of its own, which the origin pinning here cannot see and
 * so cannot pin.
 */
final class Http
{
    /**
     * Statuses worth sending the same request for again: the server
     * either said so or failed in a commonly transient way. Every other
     * status, 4xx included, is an answer a repeat cannot change. The
     * default `withRetries()` retries, and the set it may narrow.
     */
    private const array RETRYABLE_STATUSES = [429, 500, 502, 503, 504];

    /**
     * RFC 9110's and RFC 10008's idempotent methods, matched exactly. A
     * repeat of any other request can apply it twice, and neither a
     * dropped connection nor a retryable status proves the first one was
     * not applied.
     */
    private const array IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE', 'QUERY'];

    /** Doubling from here, and always inside the total timeout. */
    private const float FIRST_BACKOFF_SECONDS = 0.1;

    /** RFC 9110's three HTTP-date forms: IMF-fixdate, then the obsolete RFC 850 and asctime. */
    private const array HTTP_DATE_FORMATS = ['D, d M Y H:i:s \\G\\M\\T', 'l, d-M-y H:i:s \\G\\M\\T', 'D M j H:i:s Y'];

    /** Headers that carry a credential, and so make a base URL mandatory. */
    private const array CREDENTIAL_HEADERS = ['authorization', 'cookie'];

    /**
     * Asked for on every request and not a caller's to change. Sending it
     * keeps the transport from inflating the body itself, without a
     * bound; {@see HttpResponse} inflates instead, counting the decoded
     * bytes against the byte ceiling.
     */
    private const array ACCEPTED_ENCODINGS = ['name' => 'Accept-Encoding', 'values' => ['gzip, deflate']];

    /** Redirects followed as a GET without a body, per RFC 9110 §15.4. */
    private const array METHOD_CHANGING_REDIRECTS = [301, 302, 303];

    /** Redirects that repeat the request as it was. */
    private const array METHOD_KEEPING_REDIRECTS = [307, 308];

    /** Headers that describe a body, dropped with the body a GET redirect sheds. */
    private const array BODY_HEADERS = ['content-type', 'content-length', 'content-encoding'];

    /** Bounds an operation that never got one from the caller. */
    public const float DEFAULT_TIMEOUT_SECONDS = 30.0;

    /** Bounds a response body that never got a ceiling from the caller. */
    public const int DEFAULT_MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /** @var array{0: string, 1: string}|null origin, and the prefix a relative URL extends */
    private ?array $base = null;

    /** @var array<string, array{name: string, values: non-empty-list<string>}> */
    private array $headers = [];

    /** @var array<string, mixed> */
    private array $query = [];

    private float $timeout = self::DEFAULT_TIMEOUT_SECONDS;

    private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES;

    private int $retries = 0;

    /** @var list<int> */
    private array $retryStatuses = self::RETRYABLE_STATUSES;

    private bool $sendAsForm = false;

    private ?RequestPacer $pacer = null;

    /** Redirects followed per request; null follows none. */
    private ?int $maxRedirects = null;

    /** @var (Closure(string): bool)|null asked before every redirect is followed */
    private ?Closure $allowRedirect = null;

    private ?CookieJar $cookieJar = null;

    private readonly HttpClientInterface $transport;

    public function __construct(?HttpClientInterface $transport = null)
    {
        $this->transport = $transport ?? AmpHttpClientFactory::create();
    }

    /**
     * Prefixed to every request. Its path is a prefix joined by
     * concatenation and never replaced, and once it is set a request URL
     * must be relative to it, which is what keeps a configured
     * Authorization header on one origin.
     */
    public function withBaseUrl(#[SensitiveParameter] string $baseUrl): self
    {
        $clone = clone $this;
        $clone->base = Preflight::baseUri($baseUrl);

        return $clone;
    }

    /**
     * Headers as `'Name' => 'value'` or `'Name' => ['v1', 'v2']`, merged
     * over what this client already carries. A later call replaces an
     * earlier one for the same field name, case-insensitively, rather
     * than sending both.
     *
     * @param array<array-key, mixed> $headers
     */
    public function withHeaders(#[SensitiveParameter] array $headers): self
    {
        $clone = clone $this;
        // Array union keeps the left operand's value for a shared key,
        // so the new headers win over the ones already configured.
        $clone->headers = Preflight::headers($headers) + $this->headers;

        return $clone;
    }

    /** An `Authorization` header built from a token and a scheme name. */
    public function withToken(#[SensitiveParameter] string $token, string $scheme = 'Bearer'): self
    {
        return $this->withHeaders(['Authorization' => "{$scheme} {$token}"]);
    }

    /**
     * An `Authorization` header carrying basic credentials, built here
     * rather than handed to the transport as an option so credentials
     * follow the same one-header-per-name merge as everything else.
     */
    public function withBasicAuth(#[SensitiveParameter] string $userId, #[SensitiveParameter] string $password): self
    {
        return $this->withHeaders(['Authorization' => 'Basic ' . base64_encode("{$userId}:{$password}")]);
    }

    /**
     * Query parameters merged into every request, on top of whatever a
     * verb method is given.
     *
     * @param array<string, mixed> $query
     */
    public function withQuery(#[SensitiveParameter] array $query): self
    {
        $clone = clone $this;
        $clone->query = [...$this->query, ...$query];

        return $clone;
    }

    /**
     * The total budget for one operation, in seconds: every attempt,
     * every backoff between them, and every read of the response that
     * comes out of it, on a monotonic clock.
     */
    public function withTimeout(float $seconds): self
    {
        $clone = clone $this;
        $clone->timeout = Preflight::timeout($seconds);

        return $clone;
    }

    /** The ceiling one response body may reach; see {@see HttpResponse::body()}. */
    public function withMaxResponseBytes(int $bytes): self
    {
        $clone = clone $this;
        $clone->maxResponseBytes = Preflight::responseByteCeiling($bytes);

        return $clone;
    }

    /**
     * Sends a failed GET, HEAD, OPTIONS, TRACE, PUT or DELETE request
     * again, up to $times more times (at most 10), with backoff doubling
     * from 100 ms inside the one operation deadline. A retryable response
     * carrying a valid `Retry-After` waits at least as long as it asks.
     * Out of retries, or of budget for the next wait, the last response
     * received is returned; a transport failure with no response behind
     * it throws instead. Every other method is sent once, as a client
     * without retries sends it.
     *
     * $statuses narrows which responses are retried to a subset of 429,
     * 500, 502, 503 and 504; any other status is refused. A status left
     * out is returned as the final response at once, `Retry-After`
     * unread. An empty list retries transport failures only.
     *
     * @param list<int> $statuses
     */
    public function withRetries(int $times = 3, array $statuses = self::RETRYABLE_STATUSES): self
    {
        $clone = clone $this;
        $clone->retries = Preflight::retries($times);
        $clone->retryStatuses = Preflight::retryStatuses($statuses, self::RETRYABLE_STATUSES);

        return $clone;
    }

    /**
     * Asks $pacer for a send slot before every wire attempt, retries
     * included, and waits for it inside the one operation deadline. No
     * slot in time for the first attempt is a timeout; none in time for
     * a retry ends the retries as a wait that does not fit does.
     */
    public function withPacer(RequestPacer $pacer): self
    {
        $clone = clone $this;
        $clone->pacer = $pacer;

        return $clone;
    }

    /**
     * Follows up to $max redirects per request, inside the one deadline,
     * byte ceiling, attempt count and pacer slot of the request that
     * started them. 301, 302 and 303 are followed as a GET without a
     * body (a HEAD stays a HEAD); 307 and 308 repeat the request only
     * when its method is idempotent and its body can be sent again.
     *
     * A redirect is returned unfollowed when its `Location` is missing or
     * invalid, when it leaves https for http, when a client with a base
     * URL is sent outside that base URL, when $allow, given each target
     * URL before it is requested, answers anything but true, and when it
     * is the one past $max.
     *
     * @param (Closure(string): bool)|null $allow
     */
    public function withRedirects(int $max = 5, ?Closure $allow = null): self
    {
        $clone = clone $this;
        $clone->maxRedirects = Preflight::redirects($max);
        $clone->allowRedirect = $allow;

        return $clone;
    }

    /**
     * Keeps the cookies every response sets in $jar, redirect hops
     * included, and sends the matching ones on every request. $jar is the
     * one object clients share on purpose: give each session its own.
     * Cookies a caller sets in a `Cookie` header still need a base URL;
     * the jar's own are scoped to the host that set them, so a client
     * without a base URL may carry a jar.
     */
    public function withCookieJar(CookieJar $jar): self
    {
        $clone = clone $this;
        $clone->cookieJar = $jar;

        return $clone;
    }

    /** Sends array bodies as `application/x-www-form-urlencoded` rather than JSON. */
    public function asForm(): self
    {
        $clone = clone $this;
        $clone->sendAsForm = true;

        return $clone;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function get(#[SensitiveParameter] string $url, #[SensitiveParameter] array $query = []): HttpResponse
    {
        return $this->send('GET', $url, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function post(#[SensitiveParameter] string $url, #[SensitiveParameter] array $body = []): HttpResponse
    {
        return $this->send('POST', $url, $this->bodyOption($body));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function put(#[SensitiveParameter] string $url, #[SensitiveParameter] array $body = []): HttpResponse
    {
        return $this->send('PUT', $url, $this->bodyOption($body));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function patch(#[SensitiveParameter] string $url, #[SensitiveParameter] array $body = []): HttpResponse
    {
        return $this->send('PATCH', $url, $this->bodyOption($body));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function delete(#[SensitiveParameter] string $url, #[SensitiveParameter] array $body = []): HttpResponse
    {
        return $this->send('DELETE', $url, $this->bodyOption($body));
    }

    /**
     * The general form, for anything the verbs do not cover. $options is
     * an exact map of `headers`, `query`, `json`, `body`, and `timeout`;
     * every other option belongs to a `with*` method here.
     *
     * @param array<array-key, mixed> $options
     */
    public function send(string $method, #[SensitiveParameter] string $url, #[SensitiveParameter] array $options = []): HttpResponse
    {
        $options = Preflight::callOptions($options);

        $headers = isset($options['headers'])
            ? Preflight::headers($options['headers']) + $this->headers
            : $this->headers;

        $this->assertCredentialsAreBoundToAnOrigin($headers);

        [$target, $origin] = Preflight::target($this->base, $url);

        $query = isset($options['query']) ? [...$this->query, ...$options['query']] : $this->query;

        $retries = in_array($method, self::IDEMPOTENT_METHODS, true) ? $this->retries : 0;

        $body = [];

        if (array_key_exists('json', $options)) {
            $body['json'] = $options['json'];
        } elseif (array_key_exists('body', $options)) {
            $body['body'] = self::replayableBody($options['body'], $retries);
        }

        return $this->dispatch(
            new Hop($method, $target, $origin, $headers, $query, $body),
            $options['timeout'] ?? $this->timeout,
            $retries,
        );
    }

    /**
     * Without a base URL a call site chooses the whole URL, and so
     * chooses who receives the Authorization header.
     *
     * @param array<string, array{name: string, values: non-empty-list<string>}> $headers
     */
    private function assertCredentialsAreBoundToAnOrigin(#[SensitiveParameter] array $headers): void
    {
        if ($this->base !== null || array_intersect_key($headers, array_flip(self::CREDENTIAL_HEADERS)) === []) {
            return;
        }

        throw HttpRequestException::invalidRequest(
            'A client carrying an Authorization or Cookie header needs withBaseUrl(); reach a second origin with '
                . 'a second client.',
        );
    }

    /**
     * One attempt, then as many more as $retries allows (`withRetries()`
     * for an idempotent method, none for any other), and every redirect
     * `withRedirects()` follows, all inside a single deadline: each
     * attempt gets only what is left of it, and the {@see ResponseBudget}
     * handed to the surviving response carries the same deadline into
     * every read of it. A redirect hop is a wire attempt like a retry and
     * draws on the same count; only the request that started the chain
     * waits for the pacer's slot.
     */
    private function dispatch(#[SensitiveParameter] Hop $hop, float $timeout, int $retries): HttpResponse
    {
        $budget = new ResponseBudget($hop->method, $hop->origin, $timeout, $this->maxResponseBytes);
        $origin = $hop->origin;
        $redirects = 0;

        if ($this->pacer !== null) {
            $slot = self::reserveSlot($this->pacer, $origin, $budget);

            if ($slot === null || $slot >= $budget->remaining()) {
                throw $budget->timedOut();
            }

            if ($slot > 0.0) {
                self::pause($slot);
            }
        }

        while (true) {
            if ($budget->expired()) {
                throw $budget->timedOut();
            }

            ++$budget->attempts;
            $response = new HttpResponse(
                $this->issue($hop->method, $hop->target, $budget->applyTo($this->transportOptions($hop))),
                $budget,
                $this->transport,
            );

            if ($retries === 0 && $this->maxRedirects === null && $this->cookieJar === null) {
                // Nothing left to decide, so the response stays deferred
                // and every read of it happens where the caller asked.
                return $response;
            }

            // Waiting for the status is a read like any other:
            // HttpResponse classifies a vendor failure from the budget's
            // state and releases the response before raising. Only
            // Transport is worth another attempt.
            try {
                $status = $response->status();
            } catch (HttpRequestException $failure) {
                if ($failure->category !== HttpFailure::Transport) {
                    throw $failure;
                }

                $status = null;
            }

            if ($status !== null) {
                $this->cookieJar?->store($hop->target, $response->headers()['set-cookie'] ?? []);
            }

            if ($status !== null && !in_array($status, $this->retryStatuses, true)) {
                $next = $redirects < ($this->maxRedirects ?? 0) ? $this->redirectFrom($hop, $status, $response) : null;

                if ($next === null) {
                    return $response;
                }

                $response->discard();
                $hop = $next;
                ++$redirects;

                continue;
            }

            $wait = self::FIRST_BACKOFF_SECONDS * 2 ** ($budget->attempts - 1);

            // A wait the server asked for is never shortened: one that
            // does not fit in the budget ends the retries instead.
            if ($status !== null && $budget->attempts <= $retries) {
                $wait = max($wait, self::retryAfterSeconds($response->header('Retry-After')));
            }

            if ($budget->attempts > $retries || $wait >= $budget->remaining()) {
                return $status === null ? throw $budget->transportFailure() : $response;
            }

            // The slot is reserved while the response is still open, so a
            // retry that cannot be paced in time returns it as above.
            if ($this->pacer !== null) {
                try {
                    $slot = self::reserveSlot($this->pacer, $origin, $budget);
                } catch (Throwable $failure) {
                    $response->discard();

                    throw $failure;
                }

                if ($slot === null || max($wait, $slot) >= $budget->remaining()) {
                    return $status === null ? throw $budget->transportFailure() : $response;
                }

                $wait = max($wait, $slot);
            }

            $response->discard();
            self::pause($wait);
        }
    }

    /**
     * The request a redirect answer leads to, or null when this client
     * returns the answer instead; {@see withRedirects()} states the rules.
     */
    private function redirectFrom(#[SensitiveParameter] Hop $hop, int $status, HttpResponse $response): ?Hop
    {
        $keepsMethod = in_array($status, self::METHOD_KEEPING_REDIRECTS, true);

        if (!$keepsMethod && !in_array($status, self::METHOD_CHANGING_REDIRECTS, true)) {
            return null;
        }

        // A 307 or 308 sends the same request again, which only an
        // idempotent method with a body that still exists can afford.
        if ($keepsMethod && (!in_array($hop->method, self::IDEMPOTENT_METHODS, true) || !self::isReplayable($hop->body))) {
            return null;
        }

        $location = $response->header('Location');
        $next = $location === null ? null : Preflight::redirectTarget($hop->target, $location);

        if ($next === null) {
            return null;
        }

        [$target, $origin] = $next;

        if (str_starts_with($hop->origin, 'https:') && !str_starts_with($origin, 'https:')) {
            return null;
        }

        // A base URL is what confines this client's credentials, so a
        // redirect never takes them outside it.
        if ($this->base !== null && !str_starts_with($target, $this->base[1])) {
            return null;
        }

        if ($this->allowRedirect !== null) {
            try {
                $allowed = ($this->allowRedirect)($target) === true;
            } catch (Throwable $failure) {
                $response->discard();

                throw $failure;
            }

            if (!$allowed) {
                return null;
            }
        }

        if ($keepsMethod) {
            return new Hop($hop->method, $target, $origin, $hop->headers, [], $hop->body);
        }

        return new Hop(
            $hop->method === 'HEAD' ? 'HEAD' : 'GET',
            $target,
            $origin,
            array_diff_key($hop->headers, array_flip(self::BODY_HEADERS)),
            [],
            [],
        );
    }

    /**
     * The transport options for one wire attempt of $hop: its headers,
     * the accepted encodings, the jar's cookies for its URL after any the
     * caller set in a `Cookie` header, its query and its body. The
     * transport follows no redirect itself.
     *
     * @return array<string, mixed>
     */
    private function transportOptions(#[SensitiveParameter] Hop $hop): array
    {
        $headers = $hop->headers;
        $headers['accept-encoding'] = self::ACCEPTED_ENCODINGS;
        $jarCookies = $this->cookieJar?->header($hop->target);

        if ($jarCookies !== null) {
            $headers['cookie'] = [
                'name' => $headers['cookie']['name'] ?? 'Cookie',
                'values' => [implode('; ', [...($headers['cookie']['values'] ?? []), $jarCookies])],
            ];
        }

        $options = ['headers' => self::flattenHeaders($headers), 'max_redirects' => 0, ...$hop->body];

        if ($hop->query !== []) {
            $options['query'] = $hop->query;
        }

        return $options;
    }

    /**
     * Whether a body can be sent a second time: none, a string, an array
     * or a JSON value can; a stream resource or a Closure is consumed by
     * the first send.
     *
     * @param array<string, mixed> $body
     */
    private static function isReplayable(#[SensitiveParameter] array $body): bool
    {
        $value = $body['body'] ?? null;

        return !is_resource($value) && !$value instanceof Closure;
    }

    /**
     * The pacer's wait for $origin's next slot, a negative answer being
     * now; null when none comes within what is left of the budget.
     */
    private static function reserveSlot(RequestPacer $pacer, string $origin, ResponseBudget $budget): ?float
    {
        $slot = $pacer->reserve($origin, $budget->remaining());

        return $slot === null ? null : max(0.0, $slot);
    }

    /**
     * Issues one attempt. A transport refusing the request as it is built
     * raises from a library holding the full URL and the value it
     * refused, so that exception ends here and fixed text replaces it.
     *
     * @param array<string, mixed> $options
     */
    private function issue(
        string $method,
        #[SensitiveParameter] string $target,
        #[SensitiveParameter] array $options,
    ): ResponseInterface {
        try {
            return $this->transport->request($method, $target, $options);
        } catch (Throwable) {
            throw HttpRequestException::invalidRequest(
                'The transport refused to construct this request; check the method and the body and query values.',
            );
        }
    }

    /**
     * A stream resource or a Closure is consumed as it is read, so a
     * request that may be retried refuses one rather than resending a
     * body that is already gone. A request sent once takes it as it is.
     */
    private static function replayableBody(#[SensitiveParameter] mixed $body, int $retries): mixed
    {
        if ($retries > 0 && (is_resource($body) || $body instanceof Closure)) {
            throw HttpRequestException::invalidRequest(
                'A stream or Closure body cannot be replayed, so it cannot be sent with a method this client retries.',
            );
        }

        return $body;
    }

    /**
     * The wait a `Retry-After` value asks for, in seconds: delta-seconds,
     * or an HTTP-date measured against the wall clock, a past one being
     * zero. Anything else asks for nothing.
     */
    private static function retryAfterSeconds(?string $value): float
    {
        if ($value === null) {
            return 0.0;
        }

        if (ctype_digit($value)) {
            return (float) $value;
        }

        foreach (self::HTTP_DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

            // Warnings mark a date that only parsed by overflowing a field.
            if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
                return max(0.0, $date->getTimestamp() - microtime(true));
            }
        }

        return 0.0;
    }

    /** Suspends the caller for $seconds, leaving the loop free to run everything else. */
    private static function pause(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();

        EventLoop::delay($seconds, static fn () => $suspension->resume());

        $suspension->suspend();
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    private function bodyOption(#[SensitiveParameter] array $body): array
    {
        if ($body === []) {
            return [];
        }

        return $this->sendAsForm ? ['body' => $body] : ['json' => $body];
    }

    /**
     * The validated header map in the shape the transport takes: a
     * string for a single value and a list for several.
     *
     * @param array<string, array{name: string, values: non-empty-list<string>}> $headers
     * @return array<string, string|list<string>>
     */
    private static function flattenHeaders(#[SensitiveParameter] array $headers): array
    {
        $flattened = [];

        foreach ($headers as ['name' => $name, 'values' => $values]) {
            $flattened[$name] = count($values) === 1 ? $values[0] : $values;
        }

        return $flattened;
    }
}
