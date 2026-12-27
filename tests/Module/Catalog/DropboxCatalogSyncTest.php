<?php

declare(strict_types=1);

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

use PHPUnit\Framework\TestCase;

class DropboxCatalogSyncTest extends TestCase
{
    public function testFileUnchangedRequiresMatchingHashAndSize(): void
    {
        $hash = str_repeat('a', 64);

        static::assertTrue(DropboxCatalogSync::fileUnchanged($hash, $hash, 5000000, 5000000));
        static::assertFalse(DropboxCatalogSync::fileUnchanged($hash, str_repeat('b', 64), 5000000, 5000000));
        static::assertFalse(DropboxCatalogSync::fileUnchanged($hash, $hash, 5000000, 5000001));
        static::assertFalse(DropboxCatalogSync::fileUnchanged(null, $hash, 5000000, 5000000));
        static::assertFalse(DropboxCatalogSync::fileUnchanged($hash, null, 5000000, 5000000));
    }

    public function testFileUnchangedRejectsLegacyPartialSize(): void
    {
        $hash = str_repeat('c', 64);

        static::assertFalse(
            DropboxCatalogSync::fileUnchanged(
                $hash,
                $hash,
                DropboxCatalogSync::LEGACY_PARTIAL_SIZE,
                DropboxCatalogSync::LEGACY_PARTIAL_SIZE
            )
        );
        static::assertFalse(
            DropboxCatalogSync::fileUnchanged($hash, $hash, DropboxCatalogSync::LEGACY_PARTIAL_SIZE, 8123456)
        );
    }

    public function testCatalogUsesLocalPathOnlyForFilesystemCatalogs(): void
    {
        static::assertTrue(DropboxCatalogSync::catalogUsesLocalPath('local'));
        static::assertTrue(DropboxCatalogSync::catalogUsesLocalPath('beets'));
        static::assertFalse(DropboxCatalogSync::catalogUsesLocalPath('dropbox'));
        static::assertFalse(DropboxCatalogSync::catalogUsesLocalPath('remote'));
        static::assertFalse(DropboxCatalogSync::catalogUsesLocalPath('seafile'));
        static::assertFalse(DropboxCatalogSync::catalogUsesLocalPath('subsonic'));
        static::assertFalse(DropboxCatalogSync::catalogUsesLocalPath('beetsremote'));
    }
}
