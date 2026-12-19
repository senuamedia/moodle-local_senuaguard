<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

use InvalidArgumentException;

/**
 * A client's configuration.
 *
 * The API URL and key from the licence, the site label, the mode and the
 * bounds.
 */
final class Config
{
    /**
     * The URL as configured, without a trailing slash.
     *
     * @var string
     */
    public $api;

    /**
     * The host[:port], for Host.
     *
     * @var string
     */
    public $apiHost;

    /**
     * The host alone, for the TLS server name.
     *
     * @var string
     */
    public $host;

    /**
     * The port.
     *
     * @var int
     */
    public $port;

    /**
     * Whether TLS is used: false only for http:// to a loopback address.
     *
     * @var bool
     */
    public $tls;

    /**
     * The key.
     *
     * @var string
     */
    public $key;

    /**
     * The site label.
     *
     * @var string
     */
    public $site;

    /**
     * The mode, one of Mode's.
     *
     * @var string
     */
    public $mode;

    /**
     * The bound on the whole exchange, in milliseconds.
     *
     * @var int
     */
    public $timeoutMs;

    /**
     * The largest body asked about: a request with a larger body is not.
     *
     * @var int
     */
    public $maxBody;

    /**
     * The "<integration>/<version>", sent as X-Senua-Client.
     *
     * @var string
     */
    public $client;

    /**
     * Version 2, the keyed request, instead of version 1.
     *
     * Off by default: a client with it off sends version 1 exactly as before.
     *
     * @var bool
     */
    public $keyed;

    /**
     * The site secret, 64 lower-case hex digits.
     *
     * '' when none is set: with $keyed on, nothing is then asked. Never
     * logged, shown or sent.
     *
     * @var string
     */
    public $secret;

    /**
     * Constructs a Config.
     *
     * @param string $api
     *   The API URL: https://<host>[:<port>] (http:// only to a loopback
     *   address).
     * @param string $key
     *   The key: 1 to 256 visible ASCII characters, no space.
     * @param string $site
     *   The site label: 1 to 63 of a-z, 0-9 and -.
     * @param string $client
     *   The "<integration>/<version>".
     * @param string $mode
     *   Monitor, enforce or off.
     * @param int $timeoutMs
     *   The bound, 1 to 60000 milliseconds.
     * @param int $maxBody
     *   The largest body asked about, above 0 bytes.
     * @param bool $keyed
     *   Whether the keyed request (version 2) is sent.
     * @param string $secret
     *   The site secret, 64 lower-case hex digits, or ''.
     *
     * @throws \InvalidArgumentException
     *   Naming the setting that is wrong.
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
