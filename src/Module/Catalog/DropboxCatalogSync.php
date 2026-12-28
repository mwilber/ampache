<?php

declare(strict_types=0);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\Catalog;

/**
 * Shared helpers for Dropbox catalog verify/add decisions.
 */
final class DropboxCatalogSync
{
    /** Bytes to download when reading tags. ID3 tags on this library are well under 1 MiB. */
    public const TAG_READ_BYTES = 1048576;

    /** Size previously written by the broken Dropbox verify path. */
    public const LEGACY_PARTIAL_SIZE = 40960;

    /** Soft time budget for one web/SSE request on shared hosting. */
    public const WEB_TIME_BUDGET = 40;

    /**
     * Skip a tag re-read when Dropbox content_hash and size still match the last successful read.
     * Songs left at 40960 bytes by the old verify bug are never treated as unchanged.
     */
    public static function fileUnchanged(
        ?string $storedHash,
        ?string $remoteHash,
        int $songSize,
        int $remoteSize
    ): bool {
        if ($remoteHash === null || $remoteHash === '' || $storedHash === null || $storedHash === '') {
            return false;
        }
        if ($songSize === self::LEGACY_PARTIAL_SIZE || $remoteSize <= 0 || $songSize !== $remoteSize) {
            return false;
        }

        return hash_equals($storedHash, $remoteHash);
    }

    /**
     * Local filesystem catalogs are the only types whose path must be readable on disk.
     */
    public static function catalogUsesLocalPath(string $catalogType): bool
    {
        return in_array($catalogType, ['local', 'beets'], true);
    }
}
