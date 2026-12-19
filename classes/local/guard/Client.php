<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The verdict client.
 *
 * Builds the request the contract describes for a visitor request, sends it,
 * and reads the answer.
 */
final class Client
{
    /**
     * The client's configuration.
     *
     * @var Config
     */
    private $config;

    /**
     * What sends a request and reads its answer's head.
     *
     * @var TransportInterface
     */
    private $transport;

    /**
     * Constructs a Client.
     *
     * @param Config $config
     *   The client's configuration.
     * @param TransportInterface|null $transport
     *   What sends a request, or null for the default transport.
     */

    public function __construct(Config $config, ?TransportInterface $transport = null)
    {
        $this->config = $config;
        $this->transport = $transport ?? throw new \LogicException('The plugin gives the transport: Moodle\'s curl class.');
    }

    /**
     * The request's bytes (CONTRACT.md "The request").
     *
     * The visitor's method and target under the route, Host naming the
     * instance, the visitor's fields the contract forwards, the client's five
     * fields, the post's message when the platform gave one (X-Senua-Text), the
     * body and its length.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $mode
     *   The mode sent.
     *
     * @return string
     *   The request.
     */
    public function buildRequest(VisitorRequest $r, string $mode): string
    {
        return $this->buildRoute($r, Contract::ROUTE_PREFIX, 'X-Senua-Mode: ' . $mode . "\r\n");
    }

    /**
     * Version 1's declare request for an admin's mark (CONTRACT.md).
     *
     * See "The declare route": the verdict request built from the kept request
     * (Contract::kept, as the platform kept it with its row), with the route
     * /__senua/declare/ and X-Senua-Declare: normal (the admin's Allow) or spam
     * in place of X-Senua-Mode; byte for byte the JavaScript core's
     * buildApiDeclareRequest.
     *
     * @param array<mixed> $kept
     *   The request kept with the row.
     * @param string $mark
     *   The mark: normal or spam.
     *
     * @return string
     *   The declare request.
     *
     * @throws \InvalidArgumentException
     *   For a mark that is neither, or a record Contract::keptOk refuses.
     */
    public function buildApiDeclare(array $kept, string $mark): string
    {
        if ($mark !== Keyed::NORMAL && $mark !== Keyed::SPAM) {
            throw new \InvalidArgumentException('mark: normal or spam');
        }
        return $this->buildRoute(Contract::fromKept($kept), Contract::DECLARE_PREFIX, 'X-Senua-Declare: ' . $mark . "\r\n");
    }

    /**
     * Sends the admin's mark on a request judged with version 1.
     *
     * By version 1's declare route, from the request kept for it
     * (Answer::$kept, read back from the platform's database: checked here). A
     * declare never changes the visitor's request.
     *
     * @param array<mixed> $kept
     *   The request kept with the row.
     * @param string $mark
     *   The mark: normal or spam.
     *
     * @return string
     *   Keyed::DECLARED, the reason the instance refused it, or the unjudged
     *   reason there was no answer, read as the keyed declare's answer.
     *
     * @throws \InvalidArgumentException
     *   For a mark that is neither, or a record that cannot be sent again.
     */
    public function declareApi(array $kept, string $mark): string
    {
        $request = $this->buildApiDeclare($kept, $mark);
        $deadline = microtime(true) + $this->config->timeoutMs / 1000;
        $result = $this->transport->exchange($this->config, $request, $deadline);
        return is_string($result) ? $result : Keyed::readDeclared($result->status, $result->declared);
    }

    /**
     * A version 1 route request.
     *
     * The prefix, the site and the visitor's target, its fields, then the
     * extra line.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $prefix
     *   The route's prefix.
     * @param string $extra
     *   One more field line.
     *
     * @return string
     *   The request.
     */
    private function buildRoute(VisitorRequest $r, string $prefix, string $extra): string
    {
        $c = $this->config;
        $out = $r->method . ' ' . $prefix . $c->site . $r->target . " HTTP/1.1\r\n";
        $out .= 'Host: ' . $c->apiHost . "\r\n";
        $connection = $r->fieldsNamed('Connection');
        foreach ($r->fields as $f) {
            if (!self::safe($f[0]) || !self::safe($f[1])) {
                continue;
            }
            if (Contract::fieldRemoved($f[0], $connection) || $r->carriesVisitor($f[1])) {
                continue;
            }
            $out .= $f[0] . ': ' . $f[1] . "\r\n";
        }
        $out .= 'X-Senua-Verdict-Key: ' . $c->key . "\r\n";
        $out .= 'X-Senua-Visitor: ' . $r->visitor . "\r\n";
        $host = $r->field('Host');
        if ($host !== null && $host !== '' && self::safe($host)) {
            $out .= 'X-Senua-Host: ' . $host . "\r\n";
        }
        $out .= 'X-Senua-Client: ' . $c->client . "\r\n";
        $out .= $extra;
        $text = $r->text !== null ? Contract::textValue($r->text) : '';
        if ($text !== '') {
            $out .= Contract::TEXT_FIELD . ': ' . $text . "\r\n";
        }
        if ($r->body !== '') {
            $out .= 'Content-Length: ' . strlen($r->body) . "\r\n";
        }
        return $out . "\r\n" . $r->body;
    }

    /**
     * Whether a field's name or value carries no line break and no NUL.
     *
     * @param string $s
     *   The name or value.
     *
     * @return bool
     *   TRUE when it may go into the request.
     */
    private static function safe(string $s): bool
    {
        return strpbrk($s, "\r\n\0") === false;
    }

    /**
     * Asks the instance.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $mode
     *   The mode sent.
     *
     * @return Answer
     *   The answer's reading, or the unjudged reason it could not be had.
     */
    public function ask(VisitorRequest $r, string $mode): Answer
    {
        $deadline = microtime(true) + $this->config->timeoutMs / 1000;
        $result = $this->transport->exchange($this->config, $this->buildRequest($r, $mode), $deadline);
        if (is_string($result)) {
            return new Answer($result);
        }
        return Contract::readAnswer($result->status, $result->verdict);
    }

    /**
     * Version 2's request (CONTRACT.md "Verdict API v2").
     *
     * POST to the route with the site's label alone, the instance's Host, the
     * key, the visitor's label, the secret's id, the visitor's Host in clear,
     * the client, the mode, the keyed type and length, then the keyed request.
     * Nothing else is sent.
     *
     * @param array{secret_id: string, visitor: string, host: string, body: string} $sent
     *   Keyed::sent of the request.
     * @param string $mode
     *   The mode sent.
     *
     * @return string
     *   The request.
     */
    public function buildKeyedRequest(array $sent, string $mode): string
    {
        return $this->keyedHead(Keyed::ROUTE_PREFIX, $sent, 'X-Senua-Mode: ' . $mode . "\r\n");
    }

    /**
     * The admin's mark on a judged request.
     *
     * The same fields as its verdict but the mode, X-Senua-Declare in its
     * place, and the keyed request that was sent for it.
     *
     * @param array{secret_id: string, visitor: string, host: string, body: string} $sent
     *   What was sent for the verdict.
     * @param string $mark
     *   The mark: normal or spam.
     *
     * @return string
     *   The declare request.
     */
    public function buildDeclare(array $sent, string $mark): string
    {
        return $this->keyedHead(Keyed::DECLARE_PREFIX, $sent, 'X-Senua-Declare: ' . $mark . "\r\n");
    }

    /**
     * A version 2 request's head and body.
     *
     * @param string $prefix
     *   The route's prefix.
     * @param array{secret_id: string, visitor: string, host: string, body: string} $sent
     *   What is sent.
     * @param string $extra
     *   The mode's or the mark's field line.
     *
     * @return string
     *   The request.
     */
    private function keyedHead(string $prefix, array $sent, string $extra): string
    {
        $c = $this->config;
        $out = 'POST ' . $prefix . $c->site . " HTTP/1.1\r\n";
        $out .= 'Host: ' . $c->apiHost . "\r\n";
        $out .= 'X-Senua-Verdict-Key: ' . $c->key . "\r\n";
        $out .= 'X-Senua-Visitor: ' . $sent['visitor'] . "\r\n";
        $out .= 'X-Senua-Secret-Id: ' . $sent['secret_id'] . "\r\n";
        if ($sent['host'] !== '') {
            $out .= 'X-Senua-Host: ' . $sent['host'] . "\r\n";
        }
        $out .= 'X-Senua-Client: ' . $c->client . "\r\n";
        $out .= $extra;
        $out .= 'Content-Type: ' . Keyed::CONTENT_TYPE . "\r\n";
        $out .= 'Content-Length: ' . strlen($sent['body']) . "\r\n";
        return $out . "\r\n" . $sent['body'];
    }

    /**
     * Asks the instance with version 2.
     *
     * @param array{secret_id: string, visitor: string, host: string, body: string} $sent
     *   What is sent (Keyed::sent of the request).
     * @param string $mode
     *   The mode sent.
     *
     * @return Answer
     *   The answer's reading, its positions (informational) and what was sent,
     *   or the unjudged reason it could not be had.
     */
    public function askKeyed(array $sent, string $mode): Answer
    {
        $deadline = microtime(true) + $this->config->timeoutMs / 1000;
        $result = $this->transport->exchange($this->config, $this->buildKeyedRequest($sent, $mode), $deadline);
        $answer = is_string($result) ? new Answer($result) : Contract::readAnswer($result->status, $result->verdict);
        if (!is_string($result)) {
            $answer->positions = $result->positions;
        }
        // Kept for the admin's mark only when it is safe to store as it is
        // (a Host or a body otherwise sanitized would not be what was judged).
        $answer->sent = Sanitize::clean($sent['host']) && Sanitize::clean($sent['body']) ? $sent : null;
        return $answer;
    }

    /**
     * Sends the admin's mark on a request judged with version 2.
     *
     * The mark is "normal" for an ok, or "spam"; it is sent from what was sent
     * for its verdict (Answer::$sent, as the platform kept it). A declare never
     * changes the visitor's request.
     *
     * @param array<mixed> $sent
     *   What was sent, as the platform kept it (read back from its database:
     *   checked here).
     * @param string $mark
     *   The mark: normal or spam.
     *
     * @return string
     *   Keyed::DECLARED, the reason the instance refused it, or the unjudged
     *   reason there was no answer.
     *
     * @throws \InvalidArgumentException
     *   For a mark that is neither, or a record that cannot be sent again.
     */
    public function declare(array $sent, string $mark): string
    {
        if ($mark !== Keyed::NORMAL && $mark !== Keyed::SPAM) {
            throw new \InvalidArgumentException('mark: normal or spam');
        }
        if (!Keyed::sentOk($sent)) {
            throw new \InvalidArgumentException('sent: not a keyed request as Keyed::sent makes it');
        }
        $deadline = microtime(true) + $this->config->timeoutMs / 1000;
        $result = $this->transport->exchange($this->config, $this->buildDeclare($sent, $mark), $deadline);
        return is_string($result) ? $result : Keyed::readDeclared($result->status, $result->declared);
    }
}
