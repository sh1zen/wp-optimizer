<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Cache;
use WPS\core\Storage;

/** Own the durable SQL snapshots and the revisions that select them. */
final class DBCacheStorage
{
    public const GROUP = 'cache/db';
    private const REVISION_GROUP = 'db-revisions';

    public static function snapshots(): Storage
    {
        static $storage;
        return $storage ?? ($storage = new Storage('wpopt', true, false));
    }

    private static function revisions(): Storage
    {
        static $storage;
        return $storage ?? ($storage = new Storage('wpopt', true, false, true, true));
    }

    /** Read revisions immediately so results in flight keep their original key. */
    public static function key(string $sql, string $request_args, array $tables): string
    {
        $storage = self::revisions();
        $revisions = array($storage->load('all', self::REVISION_GROUP));
        foreach ($tables as $table) {
            $revisions[] = $storage->load(hash('sha256', $table), self::REVISION_GROUP);
        }

        return Cache::generate_key('wpopt-db-rows-v2', $sql, $request_args, $revisions);
    }

    /** Invalidate all snapshots or just those that used the changed tables. */
    public static function invalidate(array $tables = array(), int $blog_id = 0): void
    {
        $storage = self::revisions();
        $revision = wp_generate_uuid4();
        $scopes = $tables ? array_map(static fn(string $table): string => hash('sha256', $table), $tables) : array('all');
        foreach ($scopes as $scope) {
            if (!$storage->set($revision, $scope, self::REVISION_GROUP, 0, true, $blog_id)) {
                throw new \RuntimeException('WP Optimizer cannot publish a database cache revision.');
            }
        }
    }
}
