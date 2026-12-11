<?php
namespace Tribe;

class Typesense {
    private string $host;
    private string $apiKey;
    private string $projectPrefix;
    private ?array $knownTypes = null;

    private const FIELD_LIST_PARAMS = ['query_by', 'facet_by', 'group_by', 'include_fields', 'highlight_fields', 'highlight_full_fields', 'sort_by'];

    public function __construct()
    {
        $this->host = $this->resolveHost();
        $this->apiKey = $_ENV['TYPESENSE_API_KEY'] ?? 'xyz';
        $this->projectPrefix = ($_ENV['PROJECT_NAME'] ?? 'tribe') . '_';
    }

    private function resolveHost(): string
    {
        $host = trim(Auth::env('TYPESENSE_HOST'));

        if ($host === '') {
            $owner = trim(Auth::env('LOOM_PROJECT_NAME'));
            $host  = ($owner !== '' ? $owner : Auth::env('PROJECT_NAME', 'tribe')) . '_typesense:8108';
        }

        return preg_match('#^https?://#i', $host) ? rtrim($host, '/') : 'http://' . rtrim($host, '/');
    }

    /**
     * Derive the Typesense collection name from an object's type,
     * prefixed by PROJECT_NAME to avoid cross-project collisions.
     */
    private function collectionName(string $type): string
    {
        return $this->projectPrefix . $type;
    }

    /**
     * Send an HTTP request to the Typesense server.
     *
     * @return array|null Decoded JSON response, or null on failure
     */
    private function request(string $method, string $path, array|string|null $body = null, int $timeout = 5): ?array
    {
        $url = $this->host . $path;

        $opts = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: ' . (is_string($body) ? 'text/plain' : 'application/json'),
                'X-TYPESENSE-API-KEY: ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 3,
        ];

        if (is_string($body)) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } else if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $ch = curl_init();
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            error_log("[Typesense] cURL error: {$error}");
            return null;
        }

        $decoded = json_decode($response, true);

        if ($httpCode >= 400) {
            $msg = $decoded['message'] ?? $response;
            error_log("[Typesense] HTTP {$httpCode} on {$method} {$path}: {$msg}");
            return null;
        }

        if (! is_array($decoded) && is_string($response) && $response !== '') {
            return ['_raw' => $response];
        }

        return $decoded;
    }

    /**
     * Ensure a collection exists for the given type.
     * Uses an auto-schema collection so any JSON fields are accepted.
     */
    private function ensureCollection(string $type): void
    {
        $collection = $this->collectionName($type);
        $check = $this->request('GET', "/collections/{$collection}");

        // Collection already exists
        if ($check && isset($check['name'])) {
            return;
        }

        // Create with auto-schema — Typesense will detect fields from the first document
        $schema = [
            'name'                  => $collection,
            'enable_nested_fields'  => true,
            'fields'                => [
                ['name' => '.*', 'type' => 'auto'],
            ],
        ];

        $result = $this->request('POST', '/collections', $schema);

        if ($result && isset($result['name'])) {
            error_log("[Typesense] Created collection: {$collection}");
        }
    }

    /**
     * Flatten an object into a Typesense-safe document.
     * Converts the object's full JSON representation, ensuring `id` is a string
     * (Typesense requirement) and stripping null values.
     */
    private function toDocument(array $object): array
    {
        $doc = Privacy::redact($object, 'none');

        // Typesense requires `id` to be a string
        if (isset($doc['id'])) {
            $doc['id'] = (string) $doc['id'];
        }

        $doc = array_map(fn($v) => is_string($v) && $v !== strip_tags($v) ? trim(html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : $v, $doc);

        // Remove null values — Typesense rejects them
        return array_filter($doc, fn($v) => $v !== null);
    }

    // ─── Public CRUD Methods ─────────────────────────────────────────────

    /**
     * Index (upsert) an object into Typesense.
     * Called on both create (POST) and update (PATCH).
     */
    public function upsert(array $object): void
    {
        if (empty($object['type']) || empty($object['id']) || ! Privacy::canReadType((string) $object['type'], 'read')) {
            return;
        }

        $this->ensureCollection($object['type']);

        $collection = $this->collectionName($object['type']);
        $doc = $this->toDocument($object);

        $this->request('POST', "/collections/{$collection}/documents?action=upsert&dirty_values=coerce_or_drop", $doc);
    }

    public function import(string $type, array $objects): int
    {
        if ($type === '' || ! Privacy::canReadType($type, 'read')) {
            return 0;
        }

        $lines = [];

        foreach ($objects as $object) {
            if (is_array($object) && ($object['type'] ?? null) === $type && ! empty($object['id'])) {
                $lines[] = json_encode($this->toDocument($object), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }

        if (! $lines) {
            return 0;
        }

        $this->ensureCollection($type);

        $collection = $this->collectionName($type);
        $result     = $this->request('POST', "/collections/{$collection}/documents/import?action=upsert&dirty_values=coerce_or_drop", implode("\n", $lines), 60);
        $report     = isset($result['_raw']) ? explode("\n", $result['_raw']) : [json_encode($result)];

        return count(array_filter($report, fn($line) => (json_decode($line, true)['success'] ?? false) === true));
    }

    /**
     * Remove an object from Typesense.
     * Requires type and id; fetches the object first if type is unknown.
     */
    public function delete(string $type, int $id): void
    {
        if (empty($type) || !$id) {
            return;
        }

        $collection = $this->collectionName($type);
        $this->request('DELETE', "/collections/{$collection}/documents/{$id}");
    }

    // ─── Search Methods ──────────────────────────────────────────────────

    /**
     * Search a single collection by type.
     *
     * Supports all Typesense search parameters: query_by, filter_by,
     * sort_by, facet_by, group_by, group_limit, page, per_page,
     * prefix, infix, highlight_fields, highlight_full_fields,
     * include_fields, exclude_fields, pinned_hits, hidden_hits,
     * enable_overrides, pre_segmented_query, exhaustive_search,
     * drop_tokens_threshold, typo_tokens_threshold, num_typos,
     * max_facet_values, etc.
     *
     * @param string $type       The object type (maps to collection)
     * @param string $q          The search query string ('*' for match-all)
     * @param array  $options    Typesense search parameters
     * @return array             Raw Typesense response with added metadata
     */
    public function search(string $type, string $q, array $options = []): array
    {
        $type = $this->typeFromCollection($type);

        if (! $this->isSearchableType($type)) {
            return $this->emptySearchResult($q, $type);
        }

        $collection = rawurlencode($this->collectionName($type));

        // Build query parameters
        $queryParams = $this->enforcePrivacy($this->buildSearchParams($q, $options, $type), $type);

        $path = "/collections/{$collection}/documents/search?" . http_build_query($queryParams);
        $result = $this->request('GET', $path);

        if ($result === null) {
            return ['success' => false] + $this->emptySearchResult($q, $type);
        }

        // Normalize the response with metadata
        return $this->formatSearchResult($result, $q, $type);
    }

    /**
     * Search across ALL project collections in parallel via multi_search.
     * Automatically discovers all collections prefixed with PROJECT_NAME.
     *
     * @param string $q       The search query
     * @param array  $options Shared search parameters applied to every collection
     * @return array          Merged and de-duplicated results across collections
     */
    public function searchAllCollections(string $q, array $options = []): array
    {
        $collections = $this->listCollections();

        if (empty($collections)) {
            return ['success' => false] + $this->emptySearchResult($q, null);
        }

        // Build individual searches for each collection
        $searches = [];
        foreach ($collections as $col) {
            $type = $col['type'] ?? str_replace($this->projectPrefix, '', $col['name']);
            $search = [
                'collection' => $col['name'],
                'q'          => $q,
            ];

            // Apply shared options
            $params = $this->enforcePrivacy($this->buildSearchParams($q, $options, $type), $type);
            unset($params['q']); // already set above
            $search = array_merge($search, $params);

            $searches[] = $search;
        }

        $body = ['searches' => $searches];
        $result = $this->request('POST', '/multi_search', $body);

        if ($result === null || !isset($result['results'])) {
            return ['success' => false] + $this->emptySearchResult($q, null);
        }

        return $this->mergeMultiSearchResults($result['results'], $q, $collections);
    }

    /**
     * Execute a multi-search request with custom per-search parameters.
     * Each element of $searches should have at minimum 'collection' and 'q'.
     *
     * @param array $searches      Array of search objects
     * @param array $commonParams  Parameters applied to all searches
     * @return array               Raw Typesense multi_search response
     */
    public function multiSearch(array $searches, array $commonParams = []): array
    {
        $allowed = [];
        $types   = [];

        foreach (array_values($searches) as $index => $search) {
            $type = is_array($search) ? $this->typeFromCollection((string) ($search['collection'] ?? $search['type'] ?? '')) : '';

            if (! $this->isSearchableType($type)) {
                continue;
            }

            unset($search['type']);
            $search['collection'] = $this->collectionName($type);
            $allowed[$index]      = $this->enforcePrivacy($search, $type);
            $types[$index]        = $type;
        }

        $commonParams = $this->enforcePrivacy(array_diff_key($commonParams, ['collection' => true]), null);

        if (Privacy::accessLevel() !== 'full') {
            unset($commonParams['filter_by']);
        }

        $results = [];

        if ($allowed) {
            $queryString = !empty($commonParams) ? '?' . http_build_query($commonParams) : '';
            $result      = $this->request('POST', '/multi_search' . $queryString, ['searches' => array_values($allowed)]);
            $returned    = array_values($result['results'] ?? []);

            foreach (array_keys($allowed) as $position => $index) {
                $results[$index] = $this->sanitizeRawResult($returned[$position] ?? [], $types[$index]);
            }
        }

        foreach (array_keys(array_values($searches)) as $index) {
            $results[$index] = $results[$index] ?? ['found' => 0, 'hits' => [], 'facet_counts' => []];
        }

        ksort($results);

        return ['results' => array_values($results)];
    }

    /**
     * List all Typesense collections belonging to this project.
     *
     * @return array  Array of collection metadata (name, num_documents, type, fields)
     */
    public function listCollections(): array
    {
        $all = $this->request('GET', '/collections');

        if ($all === null || !is_array($all)) {
            return [];
        }

        $projectCollections = [];
        foreach ($all as $col) {
            // Only return collections belonging to this project
            if (isset($col['name']) && strpos($col['name'], $this->projectPrefix) === 0) {
                $type = substr($col['name'], strlen($this->projectPrefix));

                if (! $this->isSearchableType($type)) {
                    continue;
                }

                if (Privacy::accessLevel() === 'none') {
                    $projectCollections[] = ['name' => $col['name'], 'type' => $type];
                    continue;
                }

                $projectCollections[] = [
                    'name'           => $col['name'],
                    'type'           => $type,
                    'num_documents'  => $col['num_documents'] ?? 0,
                    'fields'         => $col['fields'] ?? [],
                    'created_at'     => $col['created_at'] ?? null,
                ];
            }
        }

        return $projectCollections;
    }

    // ─── Private Search Helpers ──────────────────────────────────────────

    private function typeFromCollection(string $name): string
    {
        $name = trim($name);
        return strpos($name, $this->projectPrefix) === 0 ? substr($name, strlen($this->projectPrefix)) : $name;
    }

    private function isSearchableType(?string $type): bool
    {
        if ($type === null || $type === '' || $type === 'webapp' || ! Privacy::canReadType($type)) {
            return false;
        }

        if ($this->knownTypes === null) {
            try {
                $this->knownTypes = array_map('strval', array_keys((new Config)->getTypes() ?: []));
            } catch (\Throwable $e) {
                error_log('[Typesense] type lookup failed: ' . $e->getMessage());
                $this->knownTypes = [];
            }
        }

        return in_array($type, $this->knownTypes, true);
    }

    private function filterIsBalanced(string $filter): bool
    {
        $depth    = 0;
        $inQuotes = false;

        foreach (str_split($filter) as $char) {
            if ($char === '`') {
                $inQuotes = ! $inQuotes;
            } else if (! $inQuotes && $char === '(') {
                $depth++;
            } else if (! $inQuotes && $char === ')' && --$depth < 0) {
                return false;
            }
        }

        return $depth === 0 && ! $inQuotes;
    }

    private function filterTouchesSecretField(string $filter, ?string $type): bool
    {
        foreach (array_merge(Privacy::SECRET_FIELDS, Privacy::secretFieldsOf($type)) as $field) {
            if (preg_match('/(^|[^A-Za-z0-9_.])' . preg_quote($field, '/') . '(\.[A-Za-z0-9_.]*)?\s*:/', $filter)) {
                return true;
            }
        }

        return false;
    }

    private function enforcePrivacy(array $params, ?string $type): array
    {
        $level = Privacy::accessLevel();

        if ($level === 'full') {
            return $params;
        }

        foreach (self::FIELD_LIST_PARAMS as $param) {
            if (! isset($params[$param]) || ! is_scalar($params[$param])) {
                unset($params[$param]);
                continue;
            }

            $fields = array_filter(array_map('trim', explode(',', (string) $params[$param])), fn($f) => $f !== '' && ! Privacy::isSecretField(preg_split('/[\s:(]/', $f)[0], $type));

            if ($fields) {
                $params[$param] = implode(',', $fields);
            } else {
                unset($params[$param]);
            }
        }

        $filter = is_scalar($params['filter_by'] ?? null) ? trim((string) $params['filter_by']) : '';

        if ($filter !== '' && (! $this->filterIsBalanced($filter) || $this->filterTouchesSecretField($filter, $type))) {
            $filter = $level === 'none' ? 'id:=__none__' : '';
        }

        if ($level === 'none') {
            $params['filter_by']           = ($filter !== '' ? '(' . $filter . ') && ' : '') . 'content_privacy:=public';
            $params['filter_curated_hits'] = 'true';
            unset($params['pinned_hits'], $params['hidden_hits'], $params['enable_overrides']);
        } else if ($filter !== '') {
            $params['filter_by'] = $filter;
        } else {
            unset($params['filter_by']);
        }

        return $params;
    }

    private function sanitizeHits(array $hits, ?string $type): array
    {
        $clean = [];

        foreach ($hits as $hit) {
            $doc     = is_array($hit['document'] ?? null) ? $hit['document'] : [];
            $docType = isset($doc['type']) ? (string) $doc['type'] : $type;

            if (! Privacy::canRead(array_merge($doc, ['type' => $docType]))) {
                continue;
            }

            $hit['document'] = Privacy::redact($doc);

            if (is_array($hit['highlights'] ?? null)) {
                $hit['highlights'] = array_values(array_filter($hit['highlights'], fn($hl) => ! Privacy::isSecretField((string) ($hl['field'] ?? ''), $docType)));
            }

            if (is_array($hit['highlight'] ?? null)) {
                foreach (array_keys($hit['highlight']) as $field) {
                    if (Privacy::isSecretField((string) $field, $docType)) {
                        unset($hit['highlight'][$field]);
                    }
                }
            }

            $clean[] = $hit;
        }

        return $clean;
    }

    private function sanitizeRawResult(array $raw, ?string $type): array
    {
        if (Privacy::accessLevel() === 'full') {
            return $raw;
        }

        if (is_array($raw['hits'] ?? null)) {
            $raw['hits'] = $this->sanitizeHits($raw['hits'], $type);
        }

        if (is_array($raw['grouped_hits'] ?? null)) {
            foreach ($raw['grouped_hits'] as $i => $group) {
                $raw['grouped_hits'][$i]['hits'] = $this->sanitizeHits(is_array($group['hits'] ?? null) ? $group['hits'] : [], $type);
            }
        }

        if (is_array($raw['facet_counts'] ?? null)) {
            $raw['facet_counts'] = array_values(array_filter($raw['facet_counts'], fn($facet) => ! Privacy::isSecretField((string) ($facet['field_name'] ?? ''), $type)));
        }

        return $raw;
    }

    /**
     * Build the Typesense query parameter array from options.
     * Automatically resolves query_by from collection schema if not provided.
     */
    private function buildSearchParams(string $q, array $options, ?string $type = null): array
    {
        $params = ['q' => $q];

        // If query_by is not specified, auto-detect string fields from the collection schema
        $queryBy = $options['query_by'] ?? null;
        if (empty($queryBy) && $type) {
            $queryBy = $this->detectQueryByFields($type);
        }
        if (!empty($queryBy)) {
            $params['query_by'] = $queryBy;
        }

        // Default highlight context window to 50 tokens (overridable via options)
        if (!isset($options['highlight_affix_num_tokens'])) {
            $params['highlight_affix_num_tokens'] = 50;
        }

        // Map all supported Typesense search parameters
        $typesenseParams = [
            'filter_by', 'sort_by', 'facet_by',
            'group_by', 'group_limit',
            'page', 'per_page',
            'prefix', 'infix',
            'highlight_fields', 'highlight_full_fields',
            'highlight_affix_num_tokens', 'highlight_start_tag', 'highlight_end_tag',
            'include_fields', 'exclude_fields',
            'pinned_hits', 'hidden_hits',
            'enable_overrides',
            'pre_segmented_query',
            'exhaustive_search',
            'drop_tokens_threshold', 'typo_tokens_threshold',
            'num_typos',
            'max_facet_values',
            'facet_query',
            'prioritize_exact_match',
            'prioritize_token_position',
            'search_cutoff_ms',
            'use_cache',
            'cache_ttl',
            'vector_query',
            'voice_query',
            'text_match_type',
            'split_join_tokens',
            'min_len_1typo', 'min_len_2typo',
            'enable_typos_for_numerical_tokens',
            'enable_typos_for_alpha_numerical_tokens',
            'enable_lazy_filter',
            'remote_embedding_timeout_ms',
            'remote_embedding_num_tries',
        ];

        foreach ($typesenseParams as $param) {
            if (isset($options[$param]) && $options[$param] !== null && $options[$param] !== '') {
                $params[$param] = $options[$param];
            }
        }

        return $params;
    }

    /**
     * Auto-detect searchable string/auto fields from a collection's schema.
     * Falls back to a wildcard if the collection doesn't exist or has only auto fields.
     */
    private function detectQueryByFields(string $type): string
    {
        $collection = $this->collectionName($type);
        $schema = $this->request('GET', "/collections/{$collection}");

        if (!$schema || !isset($schema['fields'])) {
            // Fallback: common Tribe object fields
            return 'title,name,slug,content,description,body';
        }

        $stringFields = [];
        foreach ($schema['fields'] as $field) {
            $name = $field['name'] ?? '';
            $fieldType = $field['type'] ?? '';

            // Skip internal fields and the wildcard auto-field
            if ($name === '.*' || strpos($name, '.') === 0) {
                continue;
            }

            // Accept string and string[] fields as searchable
            if (in_array($fieldType, ['string', 'string[]', 'auto'], true)) {
                $stringFields[] = $name;
            }
        }

        // If we only have auto-schema ('.*'), fall back to common field names
        if (empty($stringFields)) {
            return 'title,name,slug,content,description,body';
        }

        return implode(',', $stringFields);
    }

    /**
     * Format a single-collection Typesense search result into a consistent response.
     */
    private function formatSearchResult(array $raw, string $q, ?string $type): array
    {
        $hits = [];
        $raw = $this->sanitizeRawResult($raw, $type);

        foreach ($raw['hits'] ?? [] as $hit) {
            $doc = $hit['document'] ?? [];
            $highlights = $this->extractHighlights($hit);

            $hits[] = [
                'document'        => $doc,
                'highlights'      => $highlights,
                'text_match'      => $hit['text_match'] ?? 0,
                'text_match_info' => $hit['text_match_info'] ?? null,
            ];
        }

        $result = [
            'success'         => true,
            'query'           => $q,
            'collection'      => $type,
            'found'           => $raw['found'] ?? 0,
            'out_of'          => $raw['out_of'] ?? 0,
            'page'            => $raw['page'] ?? 1,
            'search_time_ms'  => $raw['search_time_ms'] ?? 0,
            'hits'            => $hits,
        ];

        // Include facet counts if present
        if (!empty($raw['facet_counts'])) {
            $result['facet_counts'] = $raw['facet_counts'];
        }

        // Include grouped hits if present
        if (!empty($raw['grouped_hits'])) {
            $result['grouped_hits'] = $raw['grouped_hits'];
        }

        // Include request params for debugging
        if (isset($raw['request_params'])) {
            $result['request_params'] = $raw['request_params'];
        }

        return $result;
    }

    /**
     * Merge results from a multi-collection search into a unified response.
     * Sorts all hits by text_match score descending across collections.
     */
    private function mergeMultiSearchResults(array $results, string $q, array $collections): array
    {
        $allHits = [];
        $totalFound = 0;
        $totalSearchTimeMs = 0;
        $perCollectionMeta = [];

        foreach ($results as $i => $result) {
            $colName = $collections[$i]['name'] ?? 'unknown';
            $colType = $collections[$i]['type'] ?? str_replace($this->projectPrefix, '', $colName);
            $result  = $this->sanitizeRawResult(is_array($result) ? $result : [], $colType);

            $found = $result['found'] ?? 0;
            $totalFound += $found;
            $totalSearchTimeMs = max($totalSearchTimeMs, $result['search_time_ms'] ?? 0);

            $perCollectionMeta[] = [
                'collection' => $colType,
                'found'      => $found,
            ];

            foreach ($result['hits'] ?? [] as $hit) {
                $doc = $hit['document'] ?? [];
                $doc['_collection_type'] = $colType; // tag each hit with its source collection

                $highlights = $this->extractHighlights($hit);

                $allHits[] = [
                    'document'   => $doc,
                    'highlights' => $highlights,
                    'text_match' => $hit['text_match'] ?? 0,
                ];
            }
        }

        // Sort all hits by text_match score descending (best matches first)
        usort($allHits, fn($a, $b) => ($b['text_match'] ?? 0) <=> ($a['text_match'] ?? 0));

        return [
            'success'              => true,
            'query'                => $q,
            'collection'           => null,
            'found'                => $totalFound,
            'search_time_ms'       => $totalSearchTimeMs,
            'hits'                 => $allHits,
            'collection_breakdown' => $perCollectionMeta,
        ];
    }

    /**
     * Normalise Typesense highlight data from a single hit.
     *
     * Typesense returns highlights in two shapes depending on whether the
     * matched field is top-level or nested:
     *   - `highlights` (array)  — top-level field matches, each element has a `field` key
     *   - `highlight`  (object) — nested/dot-path field matches, keyed by field path
     *
     * Both are merged here so callers never miss `<mark>` snippets from nested fields.
     */
    private function extractHighlights(array $hit): array
    {
        $highlights = [];

        // Top-level field matches (array of highlight objects)
        foreach ($hit['highlights'] ?? [] as $hl) {
            $highlights[$hl['field'] ?? ''] = [
                'snippet'        => $hl['snippet'] ?? null,
                'snippets'       => $hl['snippets'] ?? null,
                'matched_tokens' => $hl['matched_tokens'] ?? [],
            ];
        }

        // Nested field matches — Typesense returns these as a recursive map where
        // intermediate keys are object names and leaf nodes carry snippet/matched_tokens.
        // Flatten to dot-path keys (e.g. "transcription" → "transcription.text").
        $this->flattenHighlightMap($hit['highlight'] ?? [], '', $highlights);

        return $highlights;
    }

    /**
     * Recursively flatten Typesense's nested `highlight` map into dot-path keyed entries.
     *
     * Typesense structures nested highlights as recursive objects rather than flat dot-paths:
     *   {"transcription": {"text": {"snippet": "...<mark>...</mark>", "matched_tokens": [...]}}}
     *
     * This method walks the tree, accumulating the path, and writes leaf nodes
     * (those containing a `snippet` or `matched_tokens` key) into $out using their
     * full dot-path as the key — skipping any path already populated by `highlights`.
     */
    private function flattenHighlightMap(array $map, string $prefix, array &$out): void
    {
        foreach ($map as $key => $value) {
            $path = $prefix === "" ? $key : "{$prefix}.{$key}";

            if (!is_array($value)) {
                continue;
            }

            // A leaf node has `snippet` or `matched_tokens` directly on it
            if (array_key_exists('snippet', $value) || array_key_exists('matched_tokens', $value)) {
                if (!isset($out[$path])) {
                    $out[$path] = [
                        'snippet'        => $value['snippet'] ?? null,
                        'snippets'       => $value['snippets'] ?? null,
                        'matched_tokens' => $value['matched_tokens'] ?? [],
                    ];
                }
            } else {
                // Intermediate node — recurse deeper
                $this->flattenHighlightMap($value, $path, $out);
            }
        }
    }

        /**
     * Return an empty search result structure.
     */
    private function emptySearchResult(string $q, ?string $type): array
    {
        return [
            'success'        => true,
            'query'          => $q,
            'collection'     => $type,
            'found'          => 0,
            'out_of'         => 0,
            'page'           => 1,
            'search_time_ms' => 0,
            'hits'           => [],
        ];
    }
}