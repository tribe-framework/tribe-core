<?php
namespace Tribe;

use \Tribe\Config;
use \Tribe\MySQL;

class Core
{
    public static $ignored_keys;

    public function __construct()
    {
        self::$ignored_keys = ['type', 'function', 'class', 'slug', 'id', 'updated_on', 'created_on', 'user_id', 'files_descriptor', 'password_md5', 'role_slug', 'mysql_access_log', 'mysql_activity_log'];

        if (filter_var($_ENV['DISPLAY_ERRORS'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            error_reporting(E_ALL);
            ini_set('display_errors', 1);
            ini_set('display_startup_errors', 1);
        } else {
            ini_set('display_errors', 0);
            ini_set('display_startup_errors', 0);
        }
    }

    private const COMPARISON_OPERATORS = ['LIKE', 'NOT LIKE', '=', '!=', '<>', '<', '>', '<=', '>=', 'REGEXP', 'NOT REGEXP', 'RLIKE'];
    private const CONJUNCTIONS         = ['AND', 'OR'];

    private function esc(MySQL $sql, $value): string
    {
        return mysqli_real_escape_string($sql->databaseLink, is_scalar($value) ? (string) $value : '');
    }

    private function jsonPath($key): ?string
    {
        $key = is_scalar($key) ? trim((string) $key) : '';

        if (! preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $key)) {
            return null;
        }

        return '$."' . implode('"."', explode('.', $key)) . '"';
    }

    private function idList($ids): array
    {
        $ids = is_array($ids) ? $ids : explode(',', is_scalar($ids) ? (string) $ids : '');
        $ids = array_map(fn($v) => is_scalar($v) && preg_match('/^\s*\d+\s*$/', (string) $v) ? (int) $v : 0, $ids);

        return array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    }

    private function pickKeyword($value, array $allowed, string $default): string
    {
        $value = is_scalar($value) ? strtoupper(trim(preg_replace('/\s+/', ' ', (string) $value))) : '';
        return in_array($value, $allowed, true) ? $value : $default;
    }

    public function getUniqueUserID()
    {
        $sql   = new MySQL();
        $bytes = strtoupper(bin2hex(random_bytes(3)));

        $q = $sql->executeSQL("SELECT id FROM data WHERE user_id='$bytes' ORDER BY id DESC LIMIT 0,1");

        if ($q && $q[0]['id']) {
            return $this->getUniqueUserID();
        } else {
            return $bytes;
        }
    }

    public function executeShellCommand($cmd)
    {
        ob_start();
        passthru($cmd);
        $tml = ob_get_contents();
        ob_end_clean();
        return $tml;
    }

    public function slugify($string, $input_itself_is_unique = 0)
    {
        //size of slug should be less than 255 characters because of DB field, so 230 + length of uniqid()
        $slug = substr(strtolower(trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', ($string ? $string : 'untitled')))), 0, 230) . ($input_itself_is_unique ? '' : '-' . uniqid());
        return $slug;
    }

    public function unslugify($url_part)
    {
        if (strstr($url_part, '?') != null) {
            $url_part = explode('?', $url_part)[0];
        }

        return strtolower(trim(rawurlencode($url_part)));
    }

    public function pushObject(array $post, bool $overwrite_post = false)
    {
        $sql    = new MySQL();
        $config = new Config();

        $types      = $config->getTypes();
        $updated_on = time();
        $posttype   = $post['type'];

        $is_new_record = ! isset($post['id']);

        //Get title/primary module structure to understand if uniqueness of title has to be checked and to get what's the title called in that type.
        if ($posttype) {
            $title_module = $config->getTypePrimaryModule($posttype, $types);
            $title_slug   = $title_module['slug'];
            $title_unique = $title_module['unique'];
        }

        //ID Type correction
        if ($post['id'] ?? false) {
            $post['id'] = (int) $post['id'];
        }

        //Checking / using variable type if it is given with modules
        foreach ($types[$posttype]['modules'] as $module) {

            //change var_type if available, before saving to database
            if (($module['var_type'] ?? false) && array_key_exists($module['input_slug'], $post)) {
                $slug = $module['input_slug'];
                if ($module['var_type'] == 'int') {
                    $post[$slug] = (int) $post[$slug];
                } else if ($module['var_type'] == 'float') {
                    $post[$slug] = (float) $post[$slug];
                } else if ($module['var_type'] == 'bool') {
                    $post[$slug] = (bool) ($post[$slug] ?? false);
                }

            }

        }

        //Setting a slug if required (when new post or when slug update is demanded)
        if (! trim($post['slug'] ?? '') || ($post['slug_update'] ?? '')) {
            $_title_slug   = isset($title_slug) ? ($post[$title_slug] ?? '') : '';
            $_title_uniqie = $title_unique ?? '';

            $post['slug'] = $this->slugify($_title_slug, $_title_uniqie);
            unset($post['slug_update']);
        }

        //Title uniqueness if title_unique is set, function stops and returns 0 if a conflict is found
        if ($title_unique ?? false) {
            $q = $sql->executeSQL("SELECT `id` FROM `data` WHERE `type`='" . $this->esc($sql, $post['type']) . "' && `slug`='" . $this->esc($sql, $post['slug']) . "' ORDER BY `id` DESC LIMIT 0,1");

            if (is_array($q) && $q[0]['id'] && ($post['id'] ?? null) != $q[0]['id']) {
                return 0;
            }
        }

        if (! ($post['id'] ?? null)) {
            //If it's a new post, first generate an ID
            $sql->executeSQL("INSERT INTO `data` (`created_on`) VALUES ('$updated_on')");
            $post['id']    = $sql->lastInsertID();
            $is_new_record = true;
        } else if (! $overwrite_post) {
            //Avoiding over-writing of entire array: If it is not a new record, then having the array already stored makes sure only fields provided are overwritten, not the whole array.
            $post = array_merge($this->getObject($post['id']), $post);
        }

        // Add updated_on timestamp
        $post['updated_on'] = $updated_on;

        $sql->executeSQL("UPDATE `data` SET `content`='" . mysqli_real_escape_string($sql->databaseLink, json_encode(array_filter($post))) . "', `updated_on`='$updated_on' WHERE `id`='" . (int) $post['id'] . "'");
        $id = (int) $post['id'];

        if ($posttype === 'blueprint_record' && ! empty($post['active'])) {
            $sql->executeSQL("UPDATE `data` SET `content` = JSON_REMOVE(`content`, '$.active') WHERE `content`->>'$.type' = 'blueprint_record' AND `id` != '$id' AND JSON_CONTAINS_PATH(`content`, 'one', '$.active')");
        }

        return $id;
    }

    /**
     * Batch-insert/update multiple objects in a single operation to reduce SQL queries.
     *
     * Instead of N×(INSERT + UPDATE) round-trips that pushObject would perform in a loop,
     * this method batches new-row creation into a single multi-row INSERT and all content
     * updates into a single bulk UPDATE via INSERT…ON DUPLICATE KEY UPDATE.
     *
     * @param  array  $posts            Array of post arrays (same format pushObject accepts).
     * @param  bool   $overwrite_posts  When true, existing records are fully replaced instead
     *                                  of merged with their current stored data.
     * @param  int    $chunk_size       How many rows to batch per SQL statement (default 500).
     * @return array  Array of resulting IDs in the same order as the input $posts.
     */
    public function pushObjects(array $posts, bool $overwrite_posts = false, int $chunk_size = 500): array
    {
        if (empty($posts)) {
            return [];
        }

        $sql    = new MySQL();
        $config = new Config();
        $types  = $config->getTypes();

        $updated_on = time();
        $result_ids = [];

                              // ── 1. Pre-process every post (type-cast, slug, uniqueness) ────────
        $new_posts      = []; // posts that need an INSERT to get an ID
        $existing_posts = []; // posts that already have an ID

        foreach ($posts as $index => $post) {
            $posttype = $post['type'];

            // Get title/primary module info
            $title_slug   = null;
            $title_unique = false;
            if ($posttype && isset($types[$posttype])) {
                $title_module = $config->getTypePrimaryModule($posttype, $types);
                $title_slug   = $title_module['slug'];
                $title_unique = $title_module['unique'];
            }

            // ID type correction
            if ($post['id'] ?? false) {
                $post['id'] = (int) $post['id'];
            } else {
                // created_on needs to be added when post doesn't have an ID (it is new post)
                $post['created_on'] = $updated_on;
            }

            // Variable type casting from module definitions
            if (isset($types[$posttype]['modules'])) {
                foreach ($types[$posttype]['modules'] as $module) {
                    if (($module['var_type'] ?? false) && array_key_exists($module['input_slug'], $post)) {
                        $slug = $module['input_slug'];
                        if ($module['var_type'] == 'int') {
                            $post[$slug] = (int) ($post[$slug] ?? 0);
                        } else if ($module['var_type'] == 'float') {
                            $post[$slug] = (float) ($post[$slug] ?? 0);
                        } else if ($module['var_type'] == 'bool') {
                            $post[$slug] = (bool) ($post[$slug] ?? false);
                        }
                    }
                }
            }

            // Slug generation
            if (! trim($post['slug'] ?? '') || ($post['slug_update'] ?? '')) {
                $_title_slug   = isset($title_slug) ? ($post[$title_slug] ?? '') : '';
                $_title_unique = $title_unique ?? '';
                $post['slug']  = $this->slugify($_title_slug, $_title_unique);
                unset($post['slug_update']);
            }

            // Title uniqueness check (must remain individual – relies on DB state)
            if ($title_unique ?? false) {
                $q = $sql->executeSQL(
                    "SELECT `id` FROM `data` WHERE `type`='" . $this->esc($sql, $post['type']) .
                    "' && `slug`='" . $this->esc($sql, $post['slug']) . "' ORDER BY `id` DESC LIMIT 0,1"
                );
                if (is_array($q) && ($q[0]['id'] ?? false) && ($post['id'] ?? null) != $q[0]['id']) {
                    // Conflict – push 0 as the ID for this index (mirrors pushObject returning 0)
                    $result_ids[$index] = 0;
                    continue;
                }
            }

            $post['updated_on'] = $updated_on;

            if (! ($post['id'] ?? null)) {
                $new_posts[$index] = $post;
            } else {
                $existing_posts[$index] = $post;
            }
        }

        // ── 2. Batch-create IDs for all new posts ──────────────────────────
        if (! empty($new_posts)) {
            // Single multi-row INSERT to generate IDs
            $placeholders = implode(',', array_fill(0, count($new_posts), "('$updated_on')"));
            $sql->executeSQL("INSERT INTO `data` (`created_on`) VALUES $placeholders");

            // Retrieve the generated auto-increment IDs
            $first_id = $sql->lastInsertID();
            $i        = 0;
            foreach ($new_posts as $index => &$post) {
                $post['id']     = $first_id + $i;
                $post['is_new'] = true;
                $i++;
            }
            unset($post);
        }

        // ── 3. Merge existing data for updates (unless overwrite) ──────────
        if (! empty($existing_posts) && ! $overwrite_posts) {
            $ids_csv         = implode(',', array_column($existing_posts, 'id'));
            $current_objects = $this->getObjects($ids_csv); // single SELECT

            foreach ($existing_posts as $index => &$post) {
                if (isset($current_objects[$post['id']])) {
                    $post = array_merge($current_objects[$post['id']], $post);
                }
                $post['is_new'] = false;
            }
            unset($post);
        }

                                                   // ── 4. Batch UPDATE all content via INSERT … ON DUPLICATE KEY ──────
        $all_posts = $new_posts + $existing_posts; // preserve original indices

        foreach (array_chunk($all_posts, $chunk_size, true) as $chunk) {
            $values = [];
            foreach ($chunk as $post) {
                $id     = (int) $post['id'];
                $is_new = $post['is_new'] ?? true;
                unset($post['is_new']);

                $content = mysqli_real_escape_string(
                    $sql->databaseLink,
                    json_encode(array_filter($post))
                );
                $values[] = "($id, '$content', '$updated_on', '$updated_on')";
            }

            $sql->executeSQL(
                "INSERT INTO `data` (`id`, `content`, `updated_on`, `created_on`) VALUES " .
                implode(', ', $values) .
                " ON DUPLICATE KEY UPDATE `content`=VALUES(`content`), `updated_on`=VALUES(`updated_on`)"
            );
        }

        // ── 5. Build ordered result array ──────────────────────────────────
        foreach ($posts as $index => $original_post) {
            if (! isset($result_ids[$index])) {
                $merged             = $all_posts[$index] ?? null;
                $result_ids[$index] = $merged ? (int) $merged['id'] : 0;
            }
        }

        ksort($result_ids);
        return array_values($result_ids);
    }

    /**
     * Fire index_db.php as a detached background process for a single record.
     * Best-effort fast-path retry that runs in parallel with the dead-letter queue.
     *
     * Reads INDEX_DB_SCRIPT from the environment (set in docker-compose.yml).
     * Silently no-ops if the script path is missing or the file does not exist.
     */
    private function fireIndexDbScript(int $id): void
    {
        $script = getenv('INDEX_DB_SCRIPT') ?: '/var/www/html/config/index_db.php';
        if (! $script || ! file_exists($script)) {
            return;
        }
        $safeScript = escapeshellarg($script);
        shell_exec("php {$safeScript} {$id} > /dev/null 2>&1 &");
    }

    public function pushAttribute($id, $meta_key, $meta_value = ''): bool
    {
        $sql = new MySQL();

        $id   = (int) $id;
        $path = $this->jsonPath($meta_key);

        if (! ($id && $path)) {
            return 0;
        }

        if (! trim($meta_value)) { // to delete a key, when left empty
            $q = $sql->executeSQL("UPDATE data SET content = JSON_REMOVE(content, '$path') WHERE id='$id'");
        } else {
            $meta_value = $sql->databaseLink->real_escape_string($meta_value);
            $q          = $sql->executeSQL("UPDATE data SET content = JSON_SET(content, '$path', '$meta_value') WHERE id='$id'");
        }

        return 1;
    }

    public function getAttribute($identifier, $meta_key)
    {
        $attr = $this->getAttributes($identifier, $meta_key);
        return $attr[trim($meta_key)] ?? null;
    }

    public function getAttributes($identifier, $meta_keys)
    {
        $sql = new MySQL();

        $meta_keys = explode(',', $meta_keys);
        $qry       = [];

        foreach ($meta_keys as $meta_key) {
            $meta_key = trim($meta_key);

            if ($meta_key != 'content' && in_array($meta_key, $sql->schema)) {
                $qry[] = "`" . $meta_key . "`";
            } else if ($path = $this->jsonPath($meta_key)) {
                $qry[] = "`content`->>'" . $path . "' AS `" . $meta_key . "`";
            }
        }

        if (! $qry) {
            return [];
        }

        $qry = implode(', ', $qry);

        if (is_numeric($identifier)) {
            $q = $sql->executeSQL("SELECT " . $qry . " FROM `data` WHERE `id`='" . (int) $identifier . "' LIMIT 0,1");
        } else if (is_array($identifier)) {
            $q = $sql->executeSQL("SELECT $qry FROM data WHERE slug='" . $this->esc($sql, $identifier['slug'] ?? '') . "' && type='" . $this->esc($sql, $identifier['type'] ?? '') . "' LIMIT 0,1");
        } else {
            return [];
        }

        return $q[0] ?? [];
    }

    public function getObject($identifier, $object_structure = [])
    {
        $sql = new MySQL();

        //IF KEY IS NUMBERIC, IT MEANS SINGLE ID
        if (is_numeric($identifier)) {
            $q = $sql->executeSQL("SELECT * from data
                where id = '" . (int) $identifier . "'
                order by id desc
                limit 0,1
            ");
        }

        //IF ARRAY HAS SINGLE type and slug
        else if (is_array($identifier) && ($identifier['type'] ?? false) && ($identifier['slug'] ?? false)) {
            $q = $sql->executeSQL("SELECT * from data
                where
                    slug = '" . $this->esc($sql, $identifier['slug']) . "' and
                    type = '" . $this->esc($sql, $identifier['type']) . "'
                order by id desc
                limit 0,1
            ");
        } else {
            return 0;
        }

        return $this->contentCleanup($q, $object_structure, 0);
    }

    public function getObjects($identifier, $object_structure = [])
    {
        $sql = new MySQL();

        //IF CSV, COMMA SEPARATED IDS
        if (is_string($identifier) || is_int($identifier)) {
            $ids = $this->idList($identifier);

            if (! $ids) {
                return 0;
            }

            $q = $sql->executeSQL("SELECT * from data
                where id IN (" . implode(',', $ids) . ")
                order by id desc
                limit 0," . count($ids)
            );
        }

        //IF KEY IS ARRAY AS IN get_ids
        else if ($identifier[0]['id'] ?? false) {
            $ids = $this->idList(array_column($identifier, 'id'));

            if (! $ids) {
                return 0;
            }

            $q = $sql->executeSQL("SELECT * from data
                where id IN (" . implode(',', $ids) . ")
                order by id desc
                limit 0," . count($ids)
            );
        }

        //IF ARRAY HAS type and slugs
        else if (($identifier['type'] ?? false) && ($identifier['slugs'][0] ?? false)) {
            foreach ($identifier['slugs'] as $idn) {
                $_where[] = "(`type`='" . $this->esc($sql, $identifier['type']) . "' AND `slug`='" . $this->esc($sql, $idn) . "')";
            }

            $q = $sql->executeSQL("SELECT * from data
                where " . implode(' OR ', $_where) . "
                order by id desc
                limit 0," . count($identifier['slugs'])
            );
        }

        //IF ARRAY HAS multiple type-slug pairs
        else if (($identifier[0]['type'] ?? false) && ($identifier[0]['slug'] ?? false)) {
            foreach ($identifier as $idn) {
                if ($idn['slug'] ?? null) {
                    $_where[] = "(`type`='" . $this->esc($sql, $idn['type'] ?? '') . "' AND `slug`='" . $this->esc($sql, $idn['slug']) . "')";
                } else {
                    $_where[] = "(`type`='" . $this->esc($sql, $idn['type'] ?? '') . "')";
                }
            }

            $q = $sql->executeSQL("SELECT * from data
                where " . implode(' OR ', $_where) . "
                order by id desc
                limit 0," . count($identifier)
            );
        } else {
            return 0;
        }

        return $this->contentCleanup($q, $object_structure);
    }

    public function getTypeObjectsCount($type)
    {
        $sql = new MySQL();
        $q   = $sql->executeSQL("SELECT COUNT(`id`) AS `total` FROM `data` WHERE `type`='" . $this->esc($sql, $type) . "'");
        return (int) $q[0]['total'];
    }

    /**
     * Batch-fetch object counts for multiple types in a single SQL query.
     * Replaces N individual getTypeObjectsCount() calls in getTypesObject().
     *
     * @param  array $types  List of type slugs (e.g. ['post', 'event', 'webapp'])
     * @return array         Map of type => count, with 0 for any type not found
     */
    public function getTypeObjectsCounts(array $types): array
    {
        if (empty($types)) {
            return [];
        }

        $sql = new MySQL();

        // Build a safe IN list — type slugs are internal strings, but escape them anyway
        $placeholders = implode(
            ', ',
            array_map(
                fn($t) => "'" . mysqli_real_escape_string($sql->databaseLink, $t) . "'",
                $types
            )
        );

        $rows = $sql->executeSQL(
            "SELECT `content`->>'$.type' AS `type`, COUNT(`id`) AS `cnt`
			 FROM `data`
			 WHERE `content`->>'$.type' IN ($placeholders)
			 GROUP BY `content`->>'$.type'"
        );

        // Seed every requested type with 0 so callers don't need to check isset()
        $result = array_fill_keys($types, 0);

        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (isset($result[$row['type']])) {
                    $result[$row['type']] = (int) $row['cnt'];
                }
            }
        }

        return $result;
    }

    public function contentCleanup($rows, $object_structure = [], $return_multi_array = 1)
    {
        $config = new Config();
        $types  = $config->getTypes();

        if (! ($rows[0]['id'] ?? null)) {
            return 0;
        }

        foreach ($rows as $q) {
            $id = $q['id'];

            $final_response[$id]               = json_decode($q['content'], true);
            $final_response[$id]['id']         = $q['id'];
            $final_response[$id]['updated_on'] = $q['updated_on'];
            $final_response[$id]['created_on'] = $q['created_on'];

            if (is_array($object_structure ?? false) && array_keys($object_structure)) {
                $final_response[$id] = array_intersect_key($final_response[$id], $object_structure);
            }

        }

        if ($return_multi_array && count($final_response)) {
            return $final_response;
        } else if ($id) {
            return $final_response[$id];
        } else {
            return false;
        }

    }

    public function deleteObject(int $id): bool
    {
        $sql     = new MySQL();
        $config  = new Config();
        $uploads = new Uploads();
        $types   = $config->getTypes();

        if (! $id) {
            return false;
        }

        $objectToDelete = $this->getObject($id);
        $objectType     = $objectToDelete['type'] ?? null;

        if ($objectType === 'deleted_record') {
            // This is a soft-deleted record being permanently purged.
            // The original type is stored in deleted_type.
            $deletedType = $objectToDelete['deleted_type'] ?? null;

            if ($deletedType === 'file_record') {
                $uploads->deleteFileRecord($objectToDelete);
            }

            $sql->executeSQL("DELETE FROM `data` WHERE `id`={$id}");

        } elseif ($types['webapp']['soft_delete_records'] ?? false) {
            // Soft delete: mark as deleted_record; keep in DB but remove from search.
            $sql->executeSQL(
                "UPDATE `data`
				 SET `content` = JSON_SET(`content`,
				     '$.deleted_type', `content`->>'$.type',
				     '$.type',         'deleted_record'
				 )
				 WHERE `id`={$id}"
            );

        } else {
            // Hard delete.
            if ($objectType === 'file_record') {
                $uploads->deleteFileRecord($objectToDelete);
            }

            $sql->executeSQL("DELETE FROM `data` WHERE `id`={$id}");
        }

        return true;
    }

    public function deleteObjects(array $ids, string $redirect_type): bool
    {
        $sql     = new MySQL();
        $config  = new Config();
        $uploads = new Uploads();
        $types   = $config->getTypes();

        $t          = $this->getAttribute($ids[0], 'type');
        $ids_string = implode(',', array_map('intval', $ids));

        if ($t === 'deleted_record') {
            if (($this->getAttribute($ids[0], 'deleted_type') ?? '') === 'file_record') {
                $objects = $this->getObjects($ids_string) ?: [];
                foreach ($objects as $object) {
                    $uploads->deleteFileRecord($object);
                }
            }
            $sql->executeSQL("DELETE FROM `data` WHERE `id` IN ({$ids_string})");

        } elseif ($types['webapp']['soft_delete_records'] ?? false) {
            $sql->executeSQL(
                "UPDATE `data`
				 SET `content` = JSON_SET(`content`,
				     '$.deleted_type', `content`->>'$.type',
				     '$.type',         'deleted_record'
				 )
				 WHERE `id` IN ({$ids_string})"
            );

        } else {
            if ($t === 'file_record') {
                $objects = $this->getObjects($ids_string) ?: [];
                foreach ($objects as $object) {
                    $uploads->deleteFileRecord($object);
                }
            }
            $sql->executeSQL("DELETE FROM `data` WHERE `id` IN ({$ids_string})");
        }

        return true;
    }

    /**
     * Search objects using database
     */
    public function searchObjects($query, $options = [])
    {
        $type       = $options['type'] ?? null;
        $limit      = $options['limit'] ?? "0, 25";
        $sort_field = $options['sort_field'] ?? 'id';
        $sort_order = $options['sort_order'] ?? 'DESC';

        $sql   = new MySQL();
        $where = [];

        if ($type) {
            $where[] = "`type` = '" . $this->esc($sql, $type) . "'";
        }

        if ($options['show_public_objects_only'] ?? true) {
            $where[] = "`content_privacy` = 'public'";
        }

        foreach (array_filter(preg_split('/\s+/', mb_strtolower(trim((string) $query)))) as $term) {
            $where[] = "LOWER(`content`) LIKE '%" . $this->esc($sql, addcslashes($term, '%_\\')) . "%'";
        }

        $where = $where ? implode(' AND ', $where) : '1=1';
        $range = array_map('intval', array_pad(explode(',', (string) $limit), 2, 25));
        $order = $sort_field === 'id' ? '`id`' : "`content`->>'" . $this->jsonPath($sort_field) . "'";
        $ids   = $this->jsonPath($sort_field) === null ? [] : $sql->executeSQL("SELECT `id` FROM `data` WHERE {$where} ORDER BY {$order} " . (strtoupper($sort_order) === 'ASC' ? 'ASC' : 'DESC') . " LIMIT " . max(0, $range[0]) . ", " . max(1, $range[1]));

        if ($ids) {
            $byId = [];
            foreach ($this->getObjects($ids) ?: [] as $object) {
                $byId[(int) ($object['id'] ?? 0)] = $object;
            }
            $objects    = array_values(array_filter(array_map(fn($row) => $byId[(int) $row['id']] ?? null, $ids)));
            $totalCount = (int) ($sql->executeSQL("SELECT COUNT(*) AS `total` FROM `data` WHERE {$where}")[0]['total'] ?? 0);

            return [
                'objects'        => $objects,
                'total_found'    => $totalCount,
                'search_time_ms' => 0,
                'facet_counts'   => [],
                'source'         => 'database',
            ];
        }

        return [
            'objects'        => [],
            'total_found'    => 0,
            'search_time_ms' => 0,
            'facet_counts'   => [],
            'source'         => 'database',
        ];
    }

    public function getIDs(
        array $search_arr,
        string $limit = "0, 25",
        string | array $sort_field = 'id',
        string | array $sort_order = 'DESC',
        bool $show_public_objects_only = true,
        array $ignore_ids = [],
        bool $show_partial_search_results = false,
        bool $show_case_sensitive_search_results = false,
        string | array $comparison_within_module_phrase = 'LIKE',
        string | array $inbetween_same_module_phrases = 'OR',
        string $between_different_module_phrases = 'AND',
        array $range = [],
        bool $debug_show_sql_statement = false) {
        $sql = new MySQL();

        $qry_vars = $this->getIDsQueryVars($search_arr, $limit, $sort_field, $sort_order, $show_public_objects_only, $ignore_ids, $show_partial_search_results, $show_case_sensitive_search_results, $comparison_within_module_phrase, $inbetween_same_module_phrases, $between_different_module_phrases, $range, $debug_show_sql_statement);
        $qry      = $this->getIDsResultsQuery($qry_vars['search_arr'], $qry_vars['show_public_objects_only'], $qry_vars['ignore_ids'], $qry_vars['joint_modules_and_filters'], $qry_vars['priority'], $qry_vars['limit'], $qry_vars['debug_show_sql_statement']);

        $r = $sql->executeSQL($qry);
        return $r;
    }

    public function getIDsTotalCount(
        array $search_arr,
        string $limit = "0, 25",
        string | array $sort_field = 'id',
        string | array $sort_order = 'DESC',
        bool $show_public_objects_only = true,
        array $ignore_ids = [],
        bool $show_partial_search_results = false,
        bool $show_case_sensitive_search_results = false,
        string | array $comparison_within_module_phrase = 'LIKE',
        string | array $inbetween_same_module_phrases = 'OR',
        string $between_different_module_phrases = 'AND',
        array $range = [],
        bool $debug_show_sql_statement = false) {
        $sql = new MySQL();

        $qry_vars = $this->getIDsQueryVars($search_arr, $limit, $sort_field, $sort_order, $show_public_objects_only, $ignore_ids, $show_partial_search_results, $show_case_sensitive_search_results, $comparison_within_module_phrase, $inbetween_same_module_phrases, $between_different_module_phrases, $range, $debug_show_sql_statement);
        $qry      = $this->getIDsTotalCountQuery($qry_vars['search_arr'], $qry_vars['show_public_objects_only'], $qry_vars['ignore_ids'], $qry_vars['joint_modules_and_filters'], $qry_vars['priority']);

        $r = $sql->executeSQL($qry);
        return $r[0]['count'];
    }

    private function getIDsQueryVars(
        array $search_arr,
        string $limit = "0, 25",
        string | array $sort_field = 'id',
        string | array $sort_order = 'DESC',
        bool $show_public_objects_only = true,
        array $ignore_ids = [],
        bool $show_partial_search_results = false,
        bool $show_case_sensitive_search_results = false,
        string | array $comparison_within_module_phrase = 'LIKE',
        string | array $inbetween_same_module_phrases = 'OR',
        string $between_different_module_phrases = 'AND',
        array $range = [],
        bool $debug_show_sql_statement = false) {
        $sql = new MySQL();

        $sortExpression = function ($field, $order) use ($sql) {
            $order = $this->pickKeyword($order, ['ASC', 'DESC'], 'ASC');

            if (is_scalar($field) && $field != 'content' && in_array($field, $sql->schema, true)) {
                return "`" . $field . "` " . $order;
            }

            $path = $this->jsonPath($field);
            return $path ? "`content`->>'" . $path . "' " . $order : null;
        };

        if (is_array($sort_field)) {
            $priorities = [];
            foreach (array_values($sort_field) as $k => $val) {
                $expression = $sortExpression($val, is_array($sort_order) ? ($sort_order[$k] ?? 'ASC') : $sort_order);
                if ($expression) {
                    $priorities[] = $expression;
                }
            }
            $priorities[] = "`id` DESC";
            $priority     = implode(', ', $priorities);
        } else if ($sort_field == '(random)') {
            $priority = "RAND()";
        } else {
            $expression = $sortExpression($sort_field, $sort_order);

            if ($expression && in_array($sort_field, $sql->schema, true)) {
                $priority = $expression;
            } else {
                $priority = ($expression ? $expression . ", " : "") . "`id` DESC";
            }
        }

        $between_different_module_phrases = $this->pickKeyword($between_different_module_phrases, self::CONJUNCTIONS, 'AND');

        $phrase = function ($key, $value, $operator) use ($sql, $show_partial_search_results, $show_case_sensitive_search_results) {
            $path = $this->jsonPath($key);

            if ($path === null) {
                return '1=0';
            }

            $value    = $show_case_sensitive_search_results ? (string) $value : strtolower((string) $value);
            $wildcard = $show_partial_search_results ? '%' : '';
            $column   = $show_case_sensitive_search_results ? "`content`->>'" . $path . "'" : "LOWER(`content`->>'" . $path . "')";

            return $column . " " . $operator . " '" . $wildcard . $this->esc($sql, $value) . $wildcard . "'";
        };

        $query_phrases = [];
        $i             = 0;

        foreach ($search_arr as $key => $value) {
            $operator = $this->pickKeyword(is_array($comparison_within_module_phrase) ? ($comparison_within_module_phrase[$i] ?? 'LIKE') : $comparison_within_module_phrase, self::COMPARISON_OPERATORS, 'LIKE');
            $joiner   = $this->pickKeyword(is_array($inbetween_same_module_phrases) ? ($inbetween_same_module_phrases[$i] ?? 'OR') : $inbetween_same_module_phrases, self::CONJUNCTIONS, 'OR');

            if (is_array($value)) {
                $query_phrases_temp = [];
                foreach ($value as $kv => $vv) {
                    if ($kv !== 'type' && is_scalar($vv) && trim((string) $vv) != "") {
                        $query_phrases_temp[] = $phrase($key, $vv, $operator);
                    }
                }
                if ($query_phrases_temp) {
                    $query_phrases[] = '(' . join(' ' . $joiner . ' ', $query_phrases_temp) . ')';
                }
            } else if ($key !== 'type' && is_scalar($value) && trim((string) $value) != "") {
                $query_phrases[] = $phrase($key, $value, $operator);
            }

            $i++;
        }

        $joint_modules_and_filters = trim(join(' ' . $between_different_module_phrases . ' ', $query_phrases));

        $range_statement_qrys = [];
        foreach ($range as $key => $value) {
            $path = $this->jsonPath($key);

            if ($path === null || ! is_array($value)) {
                continue;
            }

            if ($value['from'] ?? false) {
                $range_statement_qrys[] = "LOWER(`content`->>'" . $path . "') >= '" . $this->esc($sql, $value['from']) . "'";
            }

            if ($value['to'] ?? false) {
                $range_statement_qrys[] = "LOWER(`content`->>'" . $path . "') <= '" . $this->esc($sql, $value['to']) . "'";
            }

        }

        if ($range_statement_qrys) {
            $range_statement           = implode(' AND ', $range_statement_qrys);
            $joint_modules_and_filters = ($joint_modules_and_filters !== '' ? $joint_modules_and_filters . ' ' . $between_different_module_phrases . ' ' : '') . '( ' . $range_statement . ' )';
        }

        return [
            'search_arr'                => array_merge($search_arr, ['type' => $this->esc($sql, $search_arr['type'] ?? '')]),
            'show_public_objects_only'  => $show_public_objects_only,
            'ignore_ids'                => $this->idList($ignore_ids),
            'joint_modules_and_filters' => $joint_modules_and_filters,
            'priority'                  => $priority,
            'limit'                     => preg_match('/^\s*\d+\s*(,\s*\d+\s*)?$/', $limit) ? $limit : '',
            'debug_show_sql_statement'  => $debug_show_sql_statement,
        ];
    }

    private function getIDsBaseCondition($search_arr, $show_public_objects_only)
    {
        return ($show_public_objects_only !== false ? "`content_privacy`='public' AND " : "") . "`type`='" . $search_arr['type'] . "'";
    }

    private function getIDsResultsQuery($search_arr, $show_public_objects_only, $ignore_ids, $joint_modules_and_filters, $priority, $limit, $debug_show_sql_statement)
    {
        $qry = "SELECT `id` FROM `data` WHERE " .
        $this->getIDsBaseCondition($search_arr, $show_public_objects_only) .
            ($joint_modules_and_filters !== '' ? ' AND (' . $joint_modules_and_filters . ')' : "") .
            ($ignore_ids ? " AND `id` NOT IN (" . implode(", ", $ignore_ids) . ")" : "") .
            " ORDER BY " . $priority .
            ($limit ? " LIMIT " . $limit : "");

        if ($debug_show_sql_statement) {
            echo $qry;
        }

        return $qry;

    }

    private function getIDsTotalCountQuery($search_arr, $show_public_objects_only, $ignore_ids, $joint_modules_and_filters, $priority)
    {
        $qry = "SELECT COUNT(`id`) AS `count` FROM `data` WHERE " .
        $this->getIDsBaseCondition($search_arr, $show_public_objects_only) .
            ($ignore_ids ? " AND `id` NOT IN (" . implode(", ", $ignore_ids) . ")" : "") .
            ($joint_modules_and_filters !== '' ? ' AND (' . $joint_modules_and_filters . ')' : "");

        return $qry;
    }
}
