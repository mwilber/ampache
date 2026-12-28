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

namespace Ampache\Module\System\Update\Migration\V7;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Store Dropbox content hashes so catalog verify can skip unchanged files
 */
final class Migration794005 extends AbstractMigration
{
    protected array $changelog = ['Add catalog_dropbox_file table for Dropbox content hashes'];

    public function migrate(): void
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        $this->updateDatabase(
            "CREATE TABLE IF NOT EXISTS `catalog_dropbox_file` (`song_id` INT(11) UNSIGNED NOT NULL, `catalog_id` INT(11) NOT NULL, `content_hash` CHAR(64) COLLATE $collation NOT NULL, `server_modified` VARCHAR(32) COLLATE $collation DEFAULT NULL, `size` INT(11) UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`song_id`), KEY `catalog_id` (`catalog_id`)) ENGINE = $engine DEFAULT CHARSET=$charset COLLATE=$collation;"
        );
    }
}
