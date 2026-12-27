<?php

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

use Ahc\Cli\IO\Interactor;
use Ampache\Config\AmpConfig;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\Repository\Model\Art;
use Ampache\Repository\Model\Catalog;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Video;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use Kunnu\Dropbox\Dropbox;
use Kunnu\Dropbox\DropboxApp;
use Kunnu\Dropbox\DropboxFile;
use Kunnu\Dropbox\Exceptions\DropboxClientException;
use Kunnu\Dropbox\Models\ModelInterface;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * This class handles all actual work in regards to remote Dropbox catalogs.
 */
class Catalog_dropbox extends Catalog
{
    private const DROPBOX_CONNECT_TIMEOUT      = 15;
    private const DROPBOX_REQUEST_TIMEOUT      = 30;
    private const DROPBOX_TAG_READ_TIMEOUT     = 30;
    private const DROPBOX_REFRESH_TOKEN_PREFIX = 'refresh:';

    private string $version     = '000002';
    private string $type        = 'dropbox';
    private string $description = 'Dropbox Remote Catalog';
    private int $count          = 0;

    private int $catalog_id;
    private string $apikey = '';
    private string $secret;
    //private string $authcode;
    private string $authtoken;

    public string $path;

    public int $getchunk;

    /** @var int[] */
    private array $videos_to_gather;

    /**
     * get_description
     * This returns the description of this catalog
     */
    public function get_description(): string
    {
        return $this->description;
    }

    /**
     * get_version
     * This returns the current version
     */
    public function get_version(): string
    {
        return $this->version;
    }

    /**
     * get_path
     * This returns the current catalog path/uri
     */
    public function get_path(): string
    {
        return $this->path;
    }

    /**
     * get_type
     * This returns the current catalog type
     */
    public function get_type(): string
    {
        return $this->type;
    }

    /**
     * get_create_help
     * This returns hints on catalog creation
     */
    public function get_create_help(): string
    {
        return "<ul><li>" . implode("</li><li>", [
            T_("Go to https://www.dropbox.com/developers/apps/create"),
            T_("Select 'Scoped access' and 'Full Dropbox' if the catalog should read existing files anywhere in Dropbox; choose 'App Folder' only if the catalog path is inside the app folder."),
            T_("Enable the files.metadata.read and files.content.read permissions on the app's Permissions tab and submit the changes."),
            T_("For quick testing, generate an access token in the OAuth 2 settings. For long-running catalogs, use an offline OAuth flow and enter the refresh token prefixed with refresh:."),
            T_("Raw Dropbox refresh tokens are accepted when creating a catalog and will be saved with the refresh: prefix."),
            T_("Copy your app key, app secret, and access token or refresh token into the following fields."),
        ]) . "</li></ul>";
    }

    /**
     * is_installed
     * This returns true or false if remote catalog is installed
     */
    public function is_installed(): bool
    {
        $sql        = "SHOW TABLES LIKE 'catalog_dropbox'";
        $db_results = Dba::query($sql);

        return (Dba::num_rows($db_results) > 0);
    }

    /**
     * install
     * This function installs the remote catalog
     */
    public function install(): bool
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        $sql = "CREATE TABLE `catalog_dropbox` (`id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `apikey` VARCHAR(255) COLLATE $collation NOT NULL, `secret` VARCHAR(255) COLLATE $collation NOT NULL, `path` VARCHAR(255) COLLATE $collation NOT NULL, `authtoken` VARCHAR(2048) COLLATE $collation NOT NULL, `getchunk` TINYINT(1) NOT NULL, `catalog_id` INT(11) NOT NULL) ENGINE = $engine DEFAULT CHARSET=$charset COLLATE=$collation";
        Dba::query($sql);
        $this->ensureFileIndexTable();

        return true;
    }

    /**
     * @return array<
     *     string,
     *     array{description: string, type: string, value?: scalar}
     * >
     */
    public function catalog_fields(): array
    {
        $fields = [];

        $fields['apikey']    = ['description' => T_('API key'), 'type' => 'text'];
        $fields['secret']    = ['description' => T_('Secret'), 'type' => 'password'];
        $fields['authtoken'] = ['description' => T_('Access Token or refresh:<token>'), 'type' => 'text'];
        $fields['path']      = ['description' => T_('Path'), 'type' => 'text', 'value' => '/'];
        $fields['getchunk']  = [
            'description' => T_('Get chunked files on analyze'),
            'type' => 'checkbox',
            'value' => true,
        ];

        return $fields;
    }

    /**
     * isReady
     */
    public function isReady(): bool
    {
        return (!empty($this->authtoken));
    }

    public function show_ready_process(): void
    {
        // $this->showAuthToken();
    }

    public function perform_ready(): void
    {
        // $this->authcode = $_REQUEST['authcode'];
        // $this->completeAuthToken();
    }

    /**
     * Constructor
     *
     * Catalog class constructor, pulls catalog information
     */
    public function __construct(?int $catalog_id = null)
    {
        if ($catalog_id) {
            $this->id = (int)$catalog_id;
            $info     = $this->get_info($catalog_id, static::DB_TABLENAME);
            foreach ($info as $key => $value) {
                $this->$key = $value;
            }
            $this->catalog_id = (int)$catalog_id;
        }
    }

    /**
     * create_type
     *
     * This creates a new catalog type entry for a catalog
     * It checks to make sure its parameters is not already used before creating
     * the catalog.
     * @param array{
     *     apikey?: ?string,
     *     secret?: ?string,
     *     authtoken?: ?string,
     *     path?: ?string,
     *     getchunk?: string|int|null,
     * } $data
     * @throws DropboxClientException
     */
    public static function create_type(string $catalog_id, array $data): bool
    {
        $apikey    = trim($data['apikey'] ?? '');
        $secret    = trim($data['secret'] ?? '');
        $authtoken = trim($data['authtoken'] ?? '');
        $path      = $data['path'] ?? '';
        $getchunk  = (int)($data['getchunk'] ?? 0);

        if (!strlen($apikey) || !strlen($secret) || !strlen($authtoken)) {
            AmpError::add('general', T_('Error: API Key, Secret and Access Token or refresh token required for Dropbox Catalogs'));

            return false;
        }
        try {
            $dropbox = self::createDropboxClient($apikey, $secret, $authtoken);
        } catch (DropboxClientException $error) {
            AmpError::add('general', T_('Invalid "API key", "secret", or "access token": ' . $error->getMessage()));

            return false;
        }

        try {
            $dropbox->listFolder($path);
        } catch (DropboxClientException $error) {
            if (!self::isDropboxRefreshToken($authtoken) && self::isDropboxInvalidAccessToken($error)) {
                $authtoken = self::formatDropboxRefreshToken($authtoken);
                try {
                    $dropbox = self::createDropboxClient($apikey, $secret, $authtoken);
                    $dropbox->listFolder($path);
                } catch (DropboxClientException $refreshError) {
                    AmpError::add('general', T_('Invalid "dropbox-path": ' . $refreshError->getMessage()));

                    return false;
                }
            } else {
                AmpError::add('general', T_('Invalid "dropbox-path": ' . $error->getMessage()));

                return false;
            }
        }

        // Make sure this catalog isn't already in use by an existing catalog
        $sql        = 'SELECT `id` FROM `catalog_dropbox` WHERE `apikey` = ?';
        $db_results = Dba::read($sql, [$apikey]);

        if (Dba::num_rows($db_results)) {
            debug_event('dropbox.catalog', 'Cannot add catalog with duplicate key ' . $apikey, 1);
            AmpError::add('general', sprintf(T_('Error: Catalog with %s already exists'), $apikey));

            return false;
        }

        $sql = 'INSERT INTO `catalog_dropbox` (`apikey`, `secret`, `authtoken`, `path`, `getchunk`, `catalog_id`) VALUES (?, ?, ?, ?, ?, ?)';
        Dba::write($sql, [$apikey, $secret, $authtoken, $path, $getchunk, $catalog_id]);

        return true;
    }

    /**
     * add_to_catalog
     * @param null|array<string, string|bool> $options
     */
    public function add_to_catalog(?array $options = null, ?Interactor $interactor = null): int
    {
        // Prevent the script from timing out
        set_time_limit(0);

        //if ($options != null) {
        //    $this->authcode = (string)$options['authcode'];
        //}

        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            require Ui::find_template('show_adds_catalog.inc.php');
            ob_flush();
            flush();
        }
        $songsadded = $this->update_remote_catalog();
        if (!defined('SSE_OUTPUT') && !defined('CLI') && !defined('API')) {
            Ui::show_box_bottom();
        }

        return $songsadded;
    }

    /**
     * update_remote_catalog
     *
     * Pulls the data from a remote catalog and adds any missing songs to the
     * database.
     */
    public function update_remote_catalog(): int
    {
        $dropbox     = $this->createDropbox();
        $this->count = 0;
        $this->ensureFileIndexTable();
        $songsadded  = $this->add_files($dropbox, $this->path);
        if (!empty($GLOBALS['ampache_sse_continue_url']) || !empty($GLOBALS['ampache_web_continue'])) {
            Ui::update_text('', T_('Catalog add paused to avoid a web timeout; continuing automatically.'));

            return $songsadded;
        }
        /* Update the Catalog last_add */
        $this->update_last_add();

        Ui::update_text('', sprintf(T_('Catalog Update Finished.  Total Media: [%s]'), $this->count));

        return $songsadded;
    }

    /**
     * add_files
     *
     * Recurses through directories and pulls out all media files
     */
    public function add_files(Dropbox $dropbox, string $path): int
    {
        debug_event('dropbox.catalog', "List contents for " . $path, 5);
        $listFolderContents = $dropbox->listFolder($path, ['recursive' => true]);
        $songsadded         = 0;
        $started            = time();
        $scanned            = 0;
        $skipped            = 0;
        $errors             = 0;
        $this->reportProgress('add', 0, 0, T_('Listing Dropbox files'), 0, 0, true);

        $processItems = function ($items) use ($dropbox, &$songsadded, &$scanned, &$skipped, &$errors, $started): bool {
            foreach ($items as $item) {
                if ($item instanceof ModelInterface && $item->getDataProperty('.tag') == "file") {
                    $subpath = $item->getDataProperty('path_display');
                    if (!is_string($subpath)) {
                        continue;
                    }
                    $scanned++;
                    try {
                        if ($this->check_remote_file($subpath)) {
                            $skipped++;
                        } elseif ($this->add_file($dropbox, $subpath)) {
                            $songsadded++;
                        } else {
                            $skipped++;
                        }
                    } catch (Throwable $error) {
                        $errors++;
                        debug_event('dropbox.catalog', 'add failed for ' . $subpath . ': ' . $error->getMessage(), 3);
                    }
                    $this->reportProgress('add', $scanned, 0, $subpath, $skipped, $errors);
                    if ($this->shouldPauseWebRun($started)) {
                        $this->requestWebContinue('add_to_catalog');

                        return false;
                    }
                }
            }

            return true;
        };

        if (!$processItems($listFolderContents->getItems())) {
            $this->reportProgress('add', $scanned, 0, T_('Paused'), $skipped, $errors, true);

            return $songsadded;
        }

        // Dropbox lists items in pages so you need to set your current
        // position then re-fetch the list from that cursor position.
        if ($listFolderContents->hasMoreItems()) {
            do {
                $cursor             = $listFolderContents->getCursor();
                $listFolderContinue = $dropbox->listFolderContinue($cursor);
                if (!$processItems($listFolderContinue->getItems())) {
                    $this->reportProgress('add', $scanned, 0, T_('Paused'), $skipped, $errors, true);

                    return $songsadded;
                }

                $listFolderContents = $listFolderContinue;
            } while ($listFolderContinue->hasMoreItems() === true);
        }

        $this->reportProgress('add', $scanned, $scanned, T_('Finished'), $skipped, $errors, true);

        return $songsadded;
    }

    public function add_file(Dropbox $dropbox, string $path): bool
    {
        if ($this->check_remote_file($path)) {
            debug_event('dropbox_catalog', 'Skipping existing media ' . $path, 5);

            return false;
        }

        try {
            $file = $dropbox->getMetadata(
                $path,
                [
                    'include_media_info' => true,
                    'include_deleted' => true
                ]
            );
            $filesize = $file->getDataProperty('size');
            if ($filesize > 0) {
                $is_audio_file = Catalog::is_audio_file($path);
                $is_video_file = Catalog::is_video_file($path);

                if ($is_audio_file) {
                    if (count($this->get_gather_types('music')) > 0 && $this->insert_song($dropbox, $path)) {
                        return true;
                    }
                    debug_event('dropbox.catalog', "read " . $path . " ignored, bad media type for this catalog.", 5);

                } elseif (count($this->get_gather_types('video')) > 0) {
                    if ($is_video_file && $this->insert_video($dropbox, $path)) {
                        return true;
                    }
                    debug_event('dropbox.catalog', "read " . $path . " ignored, bad media type for this video catalog.", 5);

                }
            } else {
                debug_event('dropbox.catalog', "read " . $path . " ignored, 0 bytes", 5);
            }
        } catch (Throwable $error) {
            debug_event('dropbox.catalog', 'read ' . $path . ' failed: ' . $error->getMessage(), 3);
        }

        return false;
    }

    /**
     * _insert_local_song
     *
     * Insert a song that isn't already in the database.
     * @throws DropboxClientException|Exception
     */
    private function insert_song(Dropbox $dropbox, string $path): bool
    {
        if ($this->check_remote_file($path)) {
            debug_event('dropbox_catalog', 'Skipping existing song ' . $path, 5);

            return false;
        }

        $meta     = $dropbox->getMetadata($path);
        $outfile  = $this->tempFilePath($path, (string) $meta->getName());
        $fileSize = (int) $meta->getDataProperty('size');
        $readSize = ((int) $this->getchunk === 1) ? DropboxCatalogSync::TAG_READ_BYTES : -1;

        try {
            // Download File
            if (!$this->download($dropbox, $path, $readSize, $outfile)) {
                debug_event('dropbox.catalog', 'failed to download file: ' . $path, 3);

                return false;
            }

            $vainfo = $this->getUtilityFactory()->createVaInfo(
                $outfile,
                $this->get_gather_types('music'),
                '',
                '',
                (string) $this->sort_pattern,
                (string) $this->rename_pattern
            );
            $vainfo->forceSize($fileSize);
            $this->runWithFileTimeout(
                $path,
                static function () use ($vainfo): void {
                    $vainfo->gather_tags();
                }
            );

            $key     = VaInfo::get_tag_type($vainfo->tags);
            $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
            if ($readSize > 0 && $fileSize > $readSize && (empty($results['artist']) || empty($results['album']))) {
                if ($this->download($dropbox, $path, -1, $outfile)) {
                    $vainfo = $this->getUtilityFactory()->createVaInfo(
                        $outfile,
                        $this->get_gather_types('music'),
                        '',
                        '',
                        (string) $this->sort_pattern,
                        (string) $this->rename_pattern
                    );
                    $vainfo->forceSize($fileSize);
                    $vainfo->gather_tags();
                    $key     = VaInfo::get_tag_type($vainfo->tags);
                    $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
                }
            }
            // Set the remote path
            $results['file']    = $path;
            $results['catalog'] = $this->id;

            // Set the remote path
            if (!empty($results['artist']) && !empty($results['album'])) {
                $this->count++;
                $results['file'] = $path;
                $song_id         = Song::insert($results);
                if ($song_id) {
                    $this->storeFileIndex((int) $song_id, $meta);
                    try {
                        if ($readSize > 0) {
                            $this->download($dropbox, $path, -1, $outfile);
                        }
                        $sql = "UPDATE `song` SET `file` = ? WHERE `id` = ?";
                        Dba::write($sql, [$outfile, $song_id]);
                        parent::gather_art([$song_id]);
                    } catch (Throwable $error) {
                        debug_event('dropbox.catalog', 'gather art failed for ' . $path . ': ' . $error->getMessage(), 3);
                    } finally {
                        $sql = "UPDATE `song` SET `file` = ? WHERE `id` = ?";
                        Dba::write($sql, [$path, $song_id]);
                    }
                }

                return ($song_id > 0);
            }

            debug_event(
                'dropbox.catalog',
                $results['file'] . " ignored because it is an orphan songs. Please check your catalog patterns.",
                5
            );

            return false;
        } finally {
            if (is_file($outfile)) {
                unlink($outfile);
            }
        }
    }

    /**
     * insert_local_video
     * This inserts a video file into the video file table the tag
     * information we can get is super sketchy so it's kind of a crap shoot here
     * @throws DropboxClientException|Exception
     */
    public function insert_video(Dropbox $dropbox, string $path): int
    {
        if ($this->check_remote_file($path)) {
            debug_event('dropbox_catalog', 'Skipping existing song ' . $path, 5);

            return 0;
        }

        /* Create the vainfo object and get info */
        $readfile = true;
        $meta     = $dropbox->getMetadata($path);
        $outfile  = $this->tempFilePath($path, (string) $meta->getName());

        // Download File
        $res = $this->download($dropbox, $path, DropboxCatalogSync::TAG_READ_BYTES, $outfile);

        if ($res) {
            $gtypes = $this->get_gather_types('video');

            $vainfo = $this->getUtilityFactory()->createVaInfo(
                $outfile,
                $gtypes,
                '',
                '',
                (string) $this->sort_pattern,
                (string) $this->rename_pattern,
                $readfile
            );
            $vainfo->forceSize((int) $meta->getDataProperty('size'));
            $vainfo->gather_tags();

            $tag_name           = VaInfo::get_tag_type($vainfo->tags, 'metadata_order_video');
            $results            = VaInfo::clean_tag_info($vainfo->tags, $tag_name, $outfile);
            $results['catalog'] = $this->id;

            $results['file'] = $outfile;
            $video_id        = Video::insert($results);
            if ($results['art']) {
                $art = new Art($video_id, 'video');
                $art->insert_url($results['art']);

                if (AmpConfig::get('generate_video_preview')) {
                    Video::generate_preview($video_id);
                }
            } else {
                $this->videos_to_gather[] = $video_id;
            }
            $results['file'] = $path;
            $sql             = "UPDATE `video` SET `file` = ? WHERE `id` = ?";
            Dba::write($sql, [$results['file'], $video_id]);
            if (is_file($outfile)) {
                unlink($outfile);
            }

            return $video_id;
        }
        debug_event('dropbox.catalog', 'failed to download file', 5);
        if (is_file($outfile)) {
            unlink($outfile);
        }

        return 0;
    }

    /**
     * @throws DropboxClientException
     */
    public function download(Dropbox $dropbox, string $path, ?int $maxlen = null, ?string $dropboxFile = null): bool
    {
        // Path cannot be null
        if (empty($path)) {
            throw new DropboxClientException("Path cannot be null.");
        }

        // Partial reads must use HTTP Range. The SDK sink writes the full body,
        // so a maxlen argument alone still downloaded every file in full.
        if ($maxlen !== null && $maxlen > 0 && is_string($dropboxFile) && $dropboxFile !== '') {
            return $this->downloadPartial($path, $maxlen, $dropboxFile);
        }

        // Make Dropbox File if target is specified
        $dropboxFile = ($dropboxFile)
            ? $dropbox->makeDropboxFile($dropboxFile, $maxlen, null, DropboxFile::MODE_WRITE)
            : null;

        // Download File
        try {
            $response = $dropbox->postToContent('/files/download', ['path' => $path], null, $dropboxFile);
            $status   = $response->getHttpStatusCode();
            if ($status == 200 || $status == 206) {
                return true;
            }
        } catch (Exception $error) {
            debug_event('dropbox.catalog', 'download error: ' . $error->getMessage(), 3);
        }

        return false;
    }

    /**
     * @throws ReflectionException|DropboxClientException
     */
    public function verify_catalog_proc(?int $limit = 0, ?Interactor $interactor = null): int
    {
        set_time_limit(0);
        $this->ensureFileIndexTable();

        $date           = time();
        $updated        = 0;
        $processed      = 0;
        $skipped        = 0;
        $errors         = 0;
        $started        = time();
        $utilityFactory = $this->getUtilityFactory();
        $dropbox        = $this->createDropbox();
        $limit          = (int) $limit;
        try {
            $count_sql   = 'SELECT COUNT(`id`) AS `total` FROM `song` WHERE `catalog` = ?';
            $count_res   = Dba::read($count_sql, [$this->id]);
            $count_row   = Dba::fetch_assoc($count_res);
            $total       = (int) ($count_row['total'] ?? 0);
            $sql         = 'SELECT `id`, `file`, `title`, `size` FROM `song` WHERE `catalog` = ? ORDER BY `id`';
            $db_results  = Dba::read($sql, [$this->id]);
            $this->reportProgress('verify', 0, $total, T_('Starting verify'), 0, 0, true);
            $interactor?->info(sprintf(T_('File count: %d'), $total), true);

            while ($row = Dba::fetch_assoc($db_results)) {
                if ($limit > 0 && $processed >= $limit) {
                    break;
                }
                $processed++;
                $path    = (string) $row['file'];
                $outfile = null;
                debug_event('dropbox.catalog', 'Starting verify on ' . $path . ' (' . $row['id'] . ')', 5);
                $this->reportProgress('verify', $processed, $total, $path, $skipped, $errors);

                try {
                    $meta = $dropbox->getMetadata($path);
                } catch (Throwable $error) {
                    $skipped++;
                    debug_event('dropbox.catalog', 'SKIP missing file (not deleted): ' . $path . ' ' . $error->getMessage(), 3);
                    $this->reportProgress('verify', $processed, $total, sprintf(T_('Skipped (missing in Dropbox): "%s"'), $row['title']), $skipped, $errors, true);
                    continue;
                }

                $remoteSize = (int) $meta->getDataProperty('size');
                $remoteHash = $meta->getDataProperty('content_hash');
                $remoteHash = is_string($remoteHash) ? $remoteHash : null;
                $stored     = $this->getFileIndex((int) $row['id']);
                if (
                    DropboxCatalogSync::fileUnchanged(
                        $stored['content_hash'] ?? null,
                        $remoteHash,
                        (int) $row['size'],
                        $remoteSize
                    )
                ) {
                    $skipped++;
                    $this->reportProgress('verify', $processed, $total, sprintf(T_('Unchanged: "%s"'), $row['title']), $skipped, $errors);
                    if ($this->shouldPauseWebRun($started)) {
                        $this->requestWebContinue('update_catalog');
                        $this->reportProgress('verify', $processed, $total, T_('Paused; continuing'), $skipped, $errors, true);

                        return $updated;
                    }
                    continue;
                }

                try {
                    $outfile = $this->tempFilePath($path, (string) $meta->getName(), (int) $row['id']);
                    $res     = $this->download($dropbox, $path, DropboxCatalogSync::TAG_READ_BYTES, $outfile);
                    if (!$res || !is_file($outfile)) {
                        $skipped++;
                        debug_event('dropbox.catalog', 'SKIP download failed (not deleted): ' . $path, 3);
                        $this->reportProgress('verify', $processed, $total, sprintf(T_('Skipped (download failed): "%s"'), $row['title']), $skipped, $errors, true);
                        continue;
                    }

                    debug_event('dropbox.catalog', 'updating song', 5);
                    $song   = new Song($row['id']);
                    $vainfo = $utilityFactory->createVaInfo(
                        $outfile,
                        $this->get_gather_types('music'),
                        '',
                        '',
                        (string) $this->sort_pattern,
                        (string) $this->rename_pattern
                    );
                    $vainfo->forceSize($remoteSize);
                    $this->runWithFileTimeout(
                        $path,
                        static function () use ($vainfo): void {
                            $vainfo->gather_tags();
                        }
                    );

                    $key     = VaInfo::get_tag_type($vainfo->tags);
                    $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
                    if (
                        $remoteSize > DropboxCatalogSync::TAG_READ_BYTES &&
                        (empty($results['artist']) || empty($results['album']) || empty($results['title']))
                    ) {
                        if ($this->download($dropbox, $path, -1, $outfile)) {
                            $vainfo = $utilityFactory->createVaInfo(
                                $outfile,
                                $this->get_gather_types('music'),
                                '',
                                '',
                                (string) $this->sort_pattern,
                                (string) $this->rename_pattern
                            );
                            $vainfo->forceSize($remoteSize);
                            $vainfo->gather_tags();
                            $key     = VaInfo::get_tag_type($vainfo->tags);
                            $results = VaInfo::clean_tag_info($vainfo->tags, $key, $outfile);
                        }
                    }
                    // Must compare to original path, not temporary location.
                    $results['file'] = $path;
                    $info            = ($song->id) ? self::update_song_from_tags($results, $song) : [];
                    $this->storeFileIndex((int) $row['id'], $meta);
                    if (!empty($info['change'])) {
                        $updated++;
                        $interactor?->info(sprintf(T_('Updated song: "%s"'), $row['title']), true);
                    }
                } catch (Throwable $error) {
                    $errors++;
                    debug_event('dropbox.catalog', 'SKIP verify error (not deleted): ' . $path . ' ' . $error->getMessage(), 3);
                    $this->reportProgress('verify', $processed, $total, sprintf(T_('Skipped (error): "%s"'), $row['title']), $skipped, $errors, true);
                } finally {
                    if (is_string($outfile) && is_file($outfile)) {
                        unlink($outfile);
                    }
                }

                if ($this->shouldPauseWebRun($started) && $processed < $total && ($limit === 0 || $processed < $limit)) {
                    $this->requestWebContinue('update_catalog');
                    $this->reportProgress('verify', $processed, $total, T_('Paused; continuing'), $skipped, $errors, true);

                    return $updated;
                }
            }

            $this->reportProgress('verify', $processed, $total, T_('Finished'), $skipped, $errors, true);
            $interactor?->info(
                sprintf(T_('Verify finished. Updated: %1$d  Skipped: %2$d  Errors: %3$d'), $updated, $skipped, $errors),
                true
            );
            if ($limit === 0) {
                $this->update_last_update($date);
            }
        } catch (DropboxClientException $error) {
            AmpError::add('general', T_('Invalid "API key", "secret", or "access token": ' . $error->getMessage()));
        }

        return $updated;
    }

    /**
     * clean_catalog_proc
     *
     * Removes songs that no longer exist.
     */
    public function clean_catalog_proc(?Interactor $interactor = null): int
    {
        $dead      = 0;
        $processed = 0;
        $errors    = 0;
        $started   = time();
        $dropbox   = $this->createDropbox();
        $this->ensureFileIndexTable();

        $count_sql  = 'SELECT COUNT(`id`) AS `total` FROM `song` WHERE `catalog` = ?';
        $count_res  = Dba::read($count_sql, [$this->id]);
        $count_row  = Dba::fetch_assoc($count_res);
        $total      = (int) ($count_row['total'] ?? 0);
        $sql        = 'SELECT `id`, `file` FROM `song` WHERE `catalog` = ? ORDER BY `id`';
        $db_results = Dba::read($sql, [$this->id]);
        $this->reportProgress('clean', 0, $total, T_('Starting clean'), 0, 0, true);

        while ($row = Dba::fetch_assoc($db_results)) {
            $processed++;
            debug_event('dropbox.catalog', 'Starting clean on ' . $row['file'] . ' (' . $row['id'] . ')', 5);
            $file = $row['file'];
            $this->reportProgress('clean', $processed, $total, (string) $file, $dead, $errors);
            try {
                $dropbox->getMetadata($file, ["include_deleted" => true]);
            } catch (DropboxClientException $error) {
                if ($error->getCode() == 409) {
                    $dead++;
                    Dba::write('DELETE FROM `song` WHERE `id` = ?', [$row['id']]);
                    Dba::write('DELETE FROM `catalog_dropbox_file` WHERE `song_id` = ?', [$row['id']]);
                    $interactor?->info(sprintf(T_('Removing song: "%s"'), $file), true);
                } else {
                    $errors++;
                    AmpError::add('general', T_('API Error: cannot connect to Dropbox.'));
                }
            }
            if ($this->shouldPauseWebRun($started) && $processed < $total) {
                $this->requestWebContinue('clean_catalog');
                $this->reportProgress('clean', $processed, $total, T_('Paused; continuing'), $dead, $errors, true);

                return $dead;
            }
        }
        $this->reportProgress('clean', $processed, $total, T_('Finished'), $dead, $errors, true);
        $this->update_last_clean();

        return $dead;
    }

    /**
     * @return string[]
     */
    public function check_catalog_proc(?Interactor $interactor = null): array
    {
        return [];
    }

    /**
     * move_catalog_proc
     * This function updates the file path of the catalog to a new location (unsupported)
     */
    public function move_catalog_proc(string $new_path): bool
    {
        return false;
    }

    /**
     * cache_catalog_proc
     */
    public function cache_catalog_proc(): bool
    {
        return false;
    }

    /**
     * check_remote_song
     *
     * checks to see if a remote song exists in the database or not
     * if it find a song it returns the UID
     */
    public function check_remote_file(string $file): ?int
    {
        $is_audio_file = Catalog::is_audio_file($file);
        if ($is_audio_file) {
            $sql = 'SELECT `id` FROM `song` WHERE `file` = ?';
        } else {
            $sql = 'SELECT `id` FROM `video` WHERE `file` = ?';
        }
        $db_results = Dba::read($sql, [$file]);
        if ($results = Dba::fetch_assoc($db_results)) {
            return (int)$results['id'];
        }

        return null;
    }

    /**
     * get_virtual_path
     * @param string $file
     */
    public function get_virtual_path($file): string
    {
        return $this->apikey . '|' . $file;
    }

    /**
     * get_rel_path
     */
    public function get_rel_path(string $file_path): string
    {
        $path = strpos($file_path, "|");
        if ($path !== false) {
            $path++;
        }

        return substr($file_path, $path);
    }

    /**
     * get_f_info
     */
    public function get_f_info(): string
    {
        return $this->apikey;
    }

    /**
     * @return array{
     *     file_path: string,
     *     file_name: string,
     *     file_size: int,
     *     file_type: string
     * }
     * @throws DropboxClientException
     */
    public function prepare_media(Podcast_Episode|Video|Song $media): array
    {
        $dropbox = $this->createDropbox();

        $file = (string) $media->file;

        try {
            set_time_limit(0);
            $meta    = $dropbox->getMetadata((string)$media->file);
            $outfile = Core::get_tmp_dir() . DIRECTORY_SEPARATOR . $meta->getName();

            // Download File
            $this->download($dropbox, $file, null, $outfile);

            $file = $outfile;
        } catch (DropboxClientException) {
            debug_event('dropbox.catalog', 'File not found on Dropbox: ' . $media->file, 5);
        }

        return [
            'file_path' => $file,
            'file_name' => $media->getFileName(),
            'file_size' => $media->size,
            'file_type' => $media->type,
        ];
    }

    /**
     * gather_art
     *
     * This runs through all of the albums and finds art for them
     * This runs through all of the needs art albums and tries
     * to find the art for them from the mp3s
     * @param Song[]|null $songs
     * @param Video[]|null $videos
     * @throws DropboxClientException
     */
    public function gather_art(?array $songs = null, ?array $videos = null, ?Interactor $interactor = null): bool
    {
        // Make sure they've actually got methods
        $art_order = AmpConfig::get('art_order');
        if (!count($art_order)) {
            $interactor?->info(
                'art_order not set, Catalog::gather_art aborting',
                true
            );
            debug_event('dropbox.catalog', 'art_order not set, Catalog::gather_art aborting', 3);

            return true;
        }
        $dropbox = $this->createDropbox();
        $songs   = $this->get_songs();

        // Prevent the script from timing out
        set_time_limit(0);

        $search_count = 0;
        $searches     = [];
        if ($songs == null) {
            $searches['album']  = $this->get_album_ids();
            $searches['artist'] = $this->get_artist_ids();
        } else {
            $searches['album']  = [];
            $searches['artist'] = [];
            foreach ($songs as $song) {
                if ($song->isNew() === false && !empty($song->file)) {
                    $meta    = $dropbox->getMetadata($song->file);
                    $outfile = $this->tempFilePath((string) $song->file, (string) $meta->getName(), (int) $song->id);

                    // Download File
                    $res = $this->download($dropbox, $song->file, DropboxCatalogSync::TAG_READ_BYTES, $outfile);
                    if ($res) {
                        $sql = "UPDATE `song` SET `file` = ? WHERE `id` = ?";
                        Dba::write($sql, [$outfile, $song->id]);
                        parent::gather_art([$song->id]);
                        $sql = "UPDATE `song` SET `file` = ? WHERE `id` = ?";
                        Dba::write($sql, [$song->file, $song->id]);
                        $search_count++;
                        if (Ui::check_ticker()) {
                            Ui::update_text('count_art_' . $this->id, $search_count);
                        }
                    }
                    if (is_file($outfile)) {
                        unlink($outfile);
                    }
                }
            }
        }

        // One last time for good measure
        Ui::update_text('count_art_' . $this->id, $search_count);

        return true;
    }

    /**
     * @deprecated Inject by constructor
     */
    private function getUtilityFactory(): UtilityFactoryInterface
    {
        global $dic;

        return $dic->get(UtilityFactoryInterface::class);
    }

    private function createDropbox(): Dropbox
    {
        return self::createDropboxClient(
            $this->apikey,
            $this->secret,
            $this->authtoken
        );
    }

    /**
     * @throws DropboxClientException
     */
    private static function createDropboxClient(string $appKey, string $appSecret, string $token): Dropbox
    {
        return new Dropbox(
            new DropboxApp($appKey, $appSecret, self::getDropboxAccessToken($appKey, $appSecret, $token)),
            [
                'http_client_handler' => self::createHttpClient(),
            ]
        );
    }

    private static function createHttpClient(): GuzzleClient
    {
        return new GuzzleClient(
            [
                'connect_timeout' => self::DROPBOX_CONNECT_TIMEOUT,
                'timeout' => self::DROPBOX_REQUEST_TIMEOUT,
            ]
        );
    }

    /**
     * @throws DropboxClientException
     */
    private static function getDropboxAccessToken(string $appKey, string $appSecret, string $token): string
    {
        if (!self::isDropboxRefreshToken($token)) {
            return $token;
        }

        $refreshToken = trim(substr($token, strlen(self::DROPBOX_REFRESH_TOKEN_PREFIX)));
        if ($refreshToken === '') {
            throw new DropboxClientException('Refresh token cannot be empty.');
        }

        try {
            $response = self::createHttpClient()->post(
                'https://api.dropboxapi.com/oauth2/token',
                [
                    'auth' => [$appKey, $appSecret],
                    'form_params' => [
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $refreshToken,
                    ],
                ]
            );
            $body = json_decode((string)$response->getBody(), true);
        } catch (Throwable $error) {
            throw new DropboxClientException(
                'Unable to refresh Dropbox access token: ' . $error->getMessage(),
                (int)$error->getCode(),
                $error
            );
        }

        if (!is_array($body) || !isset($body['access_token']) || !is_string($body['access_token'])) {
            throw new DropboxClientException('Unable to refresh Dropbox access token.');
        }

        return $body['access_token'];
    }

    private static function isDropboxRefreshToken(string $token): bool
    {
        return str_starts_with($token, self::DROPBOX_REFRESH_TOKEN_PREFIX);
    }

    private static function formatDropboxRefreshToken(string $token): string
    {
        return self::isDropboxRefreshToken($token)
            ? $token
            : self::DROPBOX_REFRESH_TOKEN_PREFIX . $token;
    }

    private static function isDropboxInvalidAccessToken(DropboxClientException $error): bool
    {
        return str_contains($error->getMessage(), 'invalid_access_token');
    }

    private function downloadPartial(string $path, int $maxlen, string $outfile): bool
    {
        try {
            $token    = self::getDropboxAccessToken($this->apikey, $this->secret, $this->authtoken);
            $response = self::createHttpClient()->post(
                'https://content.dropboxapi.com/2/files/download',
                [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $token,
                        'Dropbox-API-Arg' => json_encode(['path' => $path]) ?: '{"path":""}',
                        'Range' => 'bytes=0-' . ($maxlen - 1),
                    ],
                    'sink' => $outfile,
                    'http_errors' => false,
                ]
            );
            $status = $response->getStatusCode();
            if (($status === 200 || $status === 206) && is_file($outfile) && filesize($outfile) > 0) {
                return true;
            }
            debug_event('dropbox.catalog', 'partial download failed (' . $status . '): ' . $path, 3);
        } catch (Throwable $error) {
            debug_event('dropbox.catalog', 'partial download error: ' . $error->getMessage(), 3);
        }
        if (is_file($outfile)) {
            unlink($outfile);
        }

        return false;
    }

    private function tempFilePath(string $remotePath, string $name, int $songId = 0): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'track';

        return Core::get_tmp_dir() . DIRECTORY_SEPARATOR . 'dropbox-' . $this->id . '-' . $songId . '-' . md5($remotePath) . '-' . $safe;
    }

    private function ensureFileIndexTable(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }

        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));
        Dba::write(
            "CREATE TABLE IF NOT EXISTS `catalog_dropbox_file` (`song_id` INT(11) UNSIGNED NOT NULL, `catalog_id` INT(11) NOT NULL, `content_hash` CHAR(64) COLLATE $collation NOT NULL, `server_modified` VARCHAR(32) COLLATE $collation DEFAULT NULL, `size` INT(11) UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`song_id`), KEY `catalog_id` (`catalog_id`)) ENGINE = $engine DEFAULT CHARSET=$charset COLLATE=$collation"
        );
        $ready = true;
    }

    /**
     * @return array{content_hash?: string, size?: int}
     */
    private function getFileIndex(int $songId): array
    {
        $db_results = Dba::read('SELECT `content_hash`, `size` FROM `catalog_dropbox_file` WHERE `song_id` = ?', [$songId]);
        $row        = Dba::fetch_assoc($db_results);
        if (!is_array($row) || empty($row['content_hash'])) {
            return [];
        }

        return $row;
    }

    private function storeFileIndex(int $songId, ModelInterface $meta): void
    {
        $hash = $meta->getDataProperty('content_hash');
        if (!is_string($hash) || $hash === '') {
            return;
        }
        $modified = $meta->getDataProperty('server_modified');
        Dba::write(
            'REPLACE INTO `catalog_dropbox_file` (`song_id`, `catalog_id`, `content_hash`, `server_modified`, `size`) VALUES (?, ?, ?, ?, ?)',
            [
                $songId,
                $this->id,
                $hash,
                is_string($modified) ? $modified : null,
                (int) $meta->getDataProperty('size'),
            ]
        );
    }

    private function shouldPauseWebRun(int $started): bool
    {
        if (defined('CLI') || defined('API')) {
            return false;
        }

        return (time() - $started) >= DropboxCatalogSync::WEB_TIME_BUDGET;
    }

    private function requestWebContinue(string $action): void
    {
        if (!empty($GLOBALS['ampache_catalog_action']) && is_string($GLOBALS['ampache_catalog_action'])) {
            $action = $GLOBALS['ampache_catalog_action'];
        }
        $catalogs = rawurlencode(json_encode([(int) $this->id]) ?: '[]');
        $sseUrl   = AmpConfig::get_web_path() . '/server/sse.server.php?worker=catalog&action=' . rawurlencode($action) . '&catalogs=' . $catalogs;
        if (defined('SSE_OUTPUT')) {
            $GLOBALS['ampache_sse_continue_url'] = $sseUrl;

            return;
        }
        if (!defined('CLI') && !defined('API')) {
            $GLOBALS['ampache_web_continue'] = true;
            $pageUrl                         = AmpConfig::get_web_path('/admin') . '/catalog.php?action=' . rawurlencode($action) . '&catalogs[]=' . (int) $this->id;
            echo '<script>setTimeout(function(){ window.location = ' . json_encode($pageUrl) . '; }, 800);</script>';
            echo '<p>' . T_('Paused to avoid a web timeout. Continuing...') . '</p>';
            ob_flush();
            flush();
        }
    }

    private function reportProgress(
        string $action,
        int $done,
        int $total,
        string $current,
        int $skipped,
        int $errors,
        bool $force = false
    ): void {
        static $last = 0;
        $now         = time();
        if (!$force && $now <= $last) {
            return;
        }
        $last = $now;

        $percent = ($total > 0) ? (int) floor(($done / $total) * 100) : 0;
        $label   = $done . (($total > 0) ? ' / ' . $total . ' (' . $percent . '%)' : '');
        $safe    = scrub_out($current);

        if (defined('CLI')) {
            echo sprintf("[%s] %s  skipped:%d  errors:%d  %s\n", $action, $label, $skipped, $errors, $current);

            return;
        }

        $countId = match ($action) {
            'add' => 'add_count_' . $this->id,
            'clean' => 'clean_count_' . $this->id,
            default => 'verify_count_' . $this->id,
        };
        $dirId = match ($action) {
            'add' => 'add_dir_' . $this->id,
            'clean' => 'clean_dir_' . $this->id,
            default => 'verify_dir_' . $this->id,
        };
        $skipId = match ($action) {
            'add' => 'add_skipped_' . $this->id,
            default => 'verify_skipped_' . $this->id,
        };
        $errorId = match ($action) {
            'add' => 'add_errors_' . $this->id,
            'clean' => 'clean_errors_' . $this->id,
            default => 'verify_errors_' . $this->id,
        };

        if (defined('SSE_OUTPUT')) {
            $html = '<strong>' . scrub_out(ucfirst($action)) . '</strong>: ' . scrub_out($label)
                . '<br />' . T_('Reading') . ': ' . $safe
                . '<br />' . T_('Skipped') . ': ' . $skipped
                . '<br />' . T_('Errors') . ': ' . $errors;
            $js = '(function(){var box=document.getElementById("dropbox-catalog-progress");'
                . 'if(!box){box=document.createElement("div");box.id="dropbox-catalog-progress";'
                . 'box.style.cssText="margin:1em 0;padding:0.75em 1em;border:1px solid #888;background:rgba(0,0,0,0.04);";'
                . 'var guts=document.getElementById("guts");if(guts){guts.appendChild(box);}}'
                . 'box.innerHTML=' . json_encode($html) . ';})()';
            static $update_id = 1;
            echo 'id: ' . $update_id . "\n";
            echo 'data: ' . $js . "\n\n";
            ob_flush();
            flush();
            $update_id++;

            return;
        }

        Ui::update_text($countId, $label);
        Ui::update_text($dirId, $safe);
        if ($action !== 'clean') {
            Ui::update_text($skipId, (string) $skipped);
        }
        Ui::update_text($errorId, (string) $errors);
    }

    private function runWithFileTimeout(string $path, callable $callback): void
    {
        if (
            !function_exists('pcntl_alarm') ||
            !function_exists('pcntl_signal') ||
            !function_exists('pcntl_async_signals')
        ) {
            $callback();

            return;
        }

        $asyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($path): void {
            throw new RuntimeException('Timed out reading tags for ' . $path);
        });
        pcntl_alarm(self::DROPBOX_TAG_READ_TIMEOUT);

        try {
            $callback();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($asyncSignals);
        }
    }
}
