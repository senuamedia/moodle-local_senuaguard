<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

use InvalidArgumentException;

/** A client's configuration: the API URL and key from the licence, the site label, the mode and the bounds. */
final class Config
{
    /** @var string the URL as configured, without a trailing slash */
    public $api;

    /** @var string host[:port], for Host */
    public $apiHost;

    /** @var string the host alone, for the TLS server name */
    public $host;

    /** @var int */
    public $port;

    /** @var bool false only for http:// to a loopback address (tests) */
    public $tls;

    /** @var string */
    public $key;

    /** @var string */
    public $site;

    /** @var string one of Mode's */
    public $mode;

    /** @var int the bound on the whole exchange, milliseconds */
    public $timeoutMs;

    /** @var int a request with a larger body is not asked */
    public $maxBody;

    /** @var string "<integration>/<version>", sent as X-Senua-Client */
    public $client;

    /**
     * @var bool version 2, the keyed request, instead of version 1 (off by default: a client with it off sends
     *           version 1 exactly as before)
     */
    public $keyed;

    /**
     * @var string the site secret, 64 lower-case hex digits ('' when none is set: with $keyed on, nothing is then
     *             asked). Never logged, shown or sent.
     */
    public $secret;

    /**
     * @throws InvalidArgumentException naming the setting that is wrong
     */
    public function __construct(
        string $api,
        string $key,
        string $site,
        string $client,
        string $mode = Mode::MONITOR,
        int $timeoutMs = 100,
        int $maxBody = 1048576,
        bool $keyed = false,
        string $secret = ''
    ) {
        $url = Contract::urlOk($api);
        if ($url === null) {
            throw new InvalidArgumentException('api: https://<host>[:<port>] (http:// only to a loopback address)');
        }
        if (!Contract::keyOk($key)) {
            throw new InvalidArgumentException('key: 1 to 256 visible ASCII characters, no space');
        }
        if (!Contract::siteOk($site)) {
            throw new InvalidArgumentException('site: 1 to 63 of a-z, 0-9 and -');
        }
        $parsedMode = Contract::modeParse($mode);
        if ($parsedMode === null) {
            throw new InvalidArgumentException('mode: monitor, enforce or off');
        }
        if ($timeoutMs < 1 || $timeoutMs > 60000) {
            throw new InvalidArgumentException('timeout: 1 to 60000 milliseconds');
        }
        if ($maxBody < 1) {
            throw new InvalidArgumentException('max body: above 0 bytes');
        }
        if (preg_match('/^[\x21-\x7e]+\/[\x21-\x7e]+$/', $client) !== 1 || substr_count($client, '/') !== 1) {
            throw new InvalidArgumentException('client: <integration>/<version>');
        }
        if ($secret !== '' && !Keyed::secretOk($secret)) {
            throw new InvalidArgumentException('secret: 64 lower-case hex digits');
        }

        $this->api = rtrim($api, '/');
        $this->apiHost = $url[1];
        $this->tls = $url[0] === 1;
        $colon = strrpos($url[1], ':');
        if ($colon === false) {
            $this->host = $url[1];
            $this->port = $this->tls ? 443 : 80;
        } else {
            $this->host = substr($url[1], 0, $colon);
            $this->port = (int) substr($url[1], $colon + 1);
        }
        $this->key = $key;
        $this->site = $site;
        $this->mode = $parsedMode;
        $this->timeoutMs = $timeoutMs;
        $this->maxBody = $maxBody;
        $this->client = $client;
        $this->keyed = $keyed;
        $this->secret = $secret;
    }
}
