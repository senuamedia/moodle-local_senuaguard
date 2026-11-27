<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * A proxy or CDN in front of the site that the platform has not been told about, read from one request.
 *
 * A client reads the visitor's address as its platform reports it and never from a request field: a visitor can write
 * any field. Behind a proxy the platform has not been told to trust, that address is the proxy's for every visitor,
 * and a form's unlock, tied to the address that opened it, fails whenever the proxy's own address differs between
 * opening a form and sending it. Nothing here is guessed and no field is believed: a request (the owner's own, for the
 * settings screen) is read, and when it carries a field a proxy writes for the visitor's address, and no address in any
 * such field is the one the platform read, both are returned for the platform to show. Nothing is kept.
 */
final class ProxyStatus
{
    /**
     * The request fields a proxy or CDN writes for the visitor's address, as their vendors document them: the names
     * Contract never forwards for it, in the same order.
     */
    public const FIELDS = [
        'X-Forwarded-For', 'Forwarded', 'X-Real-IP', 'True-Client-IP', 'CF-Connecting-IP', 'CF-Connecting-IPv6',
        'Fastly-Client-IP', 'X-Client-IP', 'X-Cluster-Client-IP', 'CloudFront-Viewer-Address', 'Oxygen-Buyer-IP',
        'X-Vercel-Forwarded-For', 'X-NF-Client-Connection-IP', 'Fly-Client-IP', 'X-Azure-ClientIP', 'X-AppEngine-User-IP',
    ];

    /**
     * The addresses that are no visitor's on the public network (private, loopback and link-local ones), as
     * VisitorRequest::canonicalAddress writes an address.
     */
    private const PRIVATE = '/^(10\.|127\.|192\.168\.|169\.254\.|172\.(1[6-9]|2\d|3[01])\.'
        . '|(0000:){7}0001$|f[cd][0-9a-f]{2}:|fe[89ab][0-9a-f]:)/';

    /**
     * What a request shows of a proxy the platform has not been told about. An address read that X-Forwarded-For
     * names after another public address is a proxy's too (a hop behind the visitor), whatever the other fields name.
     *
     * @param array<int|string, mixed> $server the request, as $_SERVER holds it (a field X-Name as HTTP_X_NAME)
     * @param string $visitor the address the platform reads for this request's visitor
     * @return array{0: string, 1: string, 2: string}|null the first such field's name, its value and the address read,
     *                                                     when a field names an address and none names the one read;
     *                                                     null when no field is there, one agrees, or the address read
     *                                                     is not an address
     */
    public static function seen(array $server, string $visitor): ?array
    {
        $mine = VisitorRequest::canonicalAddress($visitor);

        if ($mine === null) {
            return null;
        }

        $first = null;

        foreach (self::FIELDS as $name) {
            $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;

            if (!\is_string($value) || $value === '') {
                continue;
            }

            $named = false;
            $publicBefore = false;
            $parts = preg_split('/[\s,;="]+/', $value, -1, PREG_SPLIT_NO_EMPTY);

            foreach (\is_array($parts) ? $parts : [] as $part) {
                $address = VisitorRequest::canonicalAddress($part);

                if ($address === null) {
                    continue;
                }

                if ($address === $mine) {
                    // the address read, named after another public address in X-Forwarded-For, is a hop behind the
                    // visitor: the platform reads a proxy's address
                    if ($name === 'X-Forwarded-For' && $publicBefore) {
                        return [$name, $value, $visitor];
                    }

                    return null;
                }

                $named = true;
                $publicBefore = $publicBefore || preg_match(self::PRIVATE, $address) !== 1;
            }

            if ($named && $first === null) {
                $first = [$name, $value];
            }
        }

        return $first === null ? null : [$first[0], $first[1], $visitor];
    }
}
