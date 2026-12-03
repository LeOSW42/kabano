<?php

namespace Kabano;

require_once($config['includes_folder'] . "database.php");

/**
 * Recherche et gestion des doublons de POI.
 */
class PoiDuplicates
{
    private function query($con, string $sql, array $params = [])
    {
        $result = pg_query_params($con, $sql, $params);

        if ($result === false) {
            throw new \RuntimeException(pg_last_error($con));
        }

        return $result;
    }

    /**
     * Retourne les couples de POI proches dont les noms sont similaires
     * et provenant de sources différentes.
     */
    public function detect(float $distanceMeters = 500, float $similarityThreshold = 0.60): array
    {
        $con = sql_connect();

        $sql = "
            WITH active_pois AS (
                SELECT DISTINCT ON (contents.id)
                    contents.id AS content_id,
                    contents.permalink,
                    contents.poi_type,
                    content_versions.name,
                    specs.geom,
                    ST_Y(specs.geom) AS lat,
                    ST_X(specs.geom) AS lon,
                    specs.source_id,
                    specs.remote_source_id
                FROM contents
                INNER JOIN content_locales
                    ON content_locales.content_id = contents.id
                INNER JOIN content_versions
                    ON content_versions.locale_id = content_locales.id
                INNER JOIN content_version_poi_specifications specs
                    ON specs.content_version_id = content_versions.id
                WHERE contents.type = 'poi'
                    AND contents.is_public = TRUE
                    AND content_versions.is_archive = FALSE
                    AND specs.source_id IS NOT NULL
                ORDER BY
                    contents.id,
                    content_versions.update_date DESC,
                    content_versions.id DESC
            )
            SELECT
                a.content_id AS id_a,
                a.permalink AS permalink_a,
                a.name AS name_a,
                a.poi_type AS poi_type_a,
                a.lat AS lat_a,
                a.lon AS lon_a,
                a.source_id AS source_a,
                a.remote_source_id AS remote_id_a,
                b.content_id AS id_b,
                b.permalink AS permalink_b,
                b.name AS name_b,
                b.poi_type AS poi_type_b,
                b.lat AS lat_b,
                b.lon AS lon_b,
                b.source_id AS source_b,
                b.remote_source_id AS remote_id_b,
                ST_Distance(a.geom::geography, b.geom::geography) AS distance
            FROM active_pois a
            INNER JOIN active_pois b
                ON a.content_id < b.content_id
                AND a.source_id <> b.source_id
                AND ST_DWithin(
                    a.geom::geography,
                    b.geom::geography,
                    $1
                )
            WHERE NOT EXISTS (
                SELECT 1
                FROM poi_duplicate_decisions decisions
                WHERE decisions.poi_id_low = a.content_id
                    AND decisions.poi_id_high = b.content_id
            )
            AND NOT EXISTS (
                SELECT 1
                FROM content_locales locale_a
                INNER JOIN content_versions version_a
                    ON version_a.locale_id = locale_a.id
                INNER JOIN content_version_poi_specifications source_a
                    ON source_a.content_version_id = version_a.id
                INNER JOIN content_locales locale_b
                    ON locale_b.content_id = b.content_id
                INNER JOIN content_versions version_b
                    ON version_b.locale_id = locale_b.id
                INNER JOIN content_version_poi_specifications source_b
                    ON source_b.content_version_id = version_b.id
                WHERE locale_a.content_id = a.content_id
                    AND version_a.is_archive = FALSE
                    AND version_b.is_archive = FALSE
                    AND source_a.source_id IS NOT NULL
                    AND source_b.source_id IS NOT NULL
                    AND source_a.source_id = source_b.source_id
            )
            ORDER BY
                distance,
                a.content_id,
                b.content_id
        ";

        try {
            $result = $this->query($con, $sql, [$distanceMeters]);
            $pairs = [];

            while ($row = pg_fetch_assoc($result)) {
                $similarity = $this->nameSimilarity(
                    $row['name_a'],
                    $row['name_b']
                );

                if ($similarity < $similarityThreshold) {
                    continue;
                }

                $row['similarity'] = $similarity;
                $pairs[] = $row;
            }

            return $pairs;
        } finally {
            pg_close($con);
        }
    }

    /**
     * Liste les sources actives d'un POI.
     *
     * @return string[]
     */
    private function getCurrentSources($con, int $contentId): array
    {
        $result = $this->query(
            $con,
            "SELECT DISTINCT specs.source_id
             FROM content_locales
             INNER JOIN content_versions
                 ON content_versions.locale_id = content_locales.id
             INNER JOIN content_version_poi_specifications specs
                 ON specs.content_version_id = content_versions.id
             WHERE content_locales.content_id = $1
                 AND content_versions.is_archive = FALSE
                 AND specs.source_id IS NOT NULL",
            [$contentId]
        );

        $sources = [];

        while ($row = pg_fetch_assoc($result)) {
            $sources[] = $row['source_id'];
        }

        return $sources;
    }

    /**
     * Enregistre qu’un couple ne doit plus être proposé.
     */
    public function dismiss(int $idA, int $idB, int $userId): void
    {
        [$low, $high] = $this->orderedIds($idA, $idB);
        $con = sql_connect();

        try {
            $this->query(
                $con,
                "INSERT INTO poi_duplicate_decisions
                    (poi_id_low, poi_id_high, created_by)
                 VALUES ($1, $2, $3)
                 ON CONFLICT (poi_id_low, poi_id_high) DO NOTHING",
                [$low, $high, $userId]
            );
        } finally {
            pg_close($con);
        }
    }

    public function listDismissed(): array
    {
        $con = sql_connect();

        try {
            $result = $this->query(
                $con,
                "SELECT
                    decisions.poi_id_low,
                    decisions.poi_id_high,
                    decisions.created_by,
                    poi_low.permalink AS permalink_low,
                    poi_low.name AS name_low,
                    poi_high.permalink AS permalink_high,
                    poi_high.name AS name_high
                FROM poi_duplicate_decisions decisions
                LEFT JOIN LATERAL (
                    SELECT
                        contents.permalink,
                        content_versions.name
                    FROM contents
                    INNER JOIN content_locales
                        ON content_locales.content_id = contents.id
                    INNER JOIN content_versions
                        ON content_versions.locale_id = content_locales.id
                    WHERE contents.id = decisions.poi_id_low
                        AND contents.type = 'poi'
                        AND content_versions.is_archive = FALSE
                    ORDER BY
                        content_versions.update_date DESC,
                        content_versions.id DESC
                    LIMIT 1
                ) poi_low ON TRUE
                LEFT JOIN LATERAL (
                    SELECT
                        contents.permalink,
                        content_versions.name
                    FROM contents
                    INNER JOIN content_locales
                        ON content_locales.content_id = contents.id
                    INNER JOIN content_versions
                        ON content_versions.locale_id = content_locales.id
                    WHERE contents.id = decisions.poi_id_high
                        AND contents.type = 'poi'
                        AND content_versions.is_archive = FALSE
                    ORDER BY
                        content_versions.update_date DESC,
                        content_versions.id DESC
                    LIMIT 1
                ) poi_high ON TRUE
                ORDER BY
                    decisions.poi_id_low,
                    decisions.poi_id_high"
            );

            $decisions = [];

            while ($row = pg_fetch_assoc($result)) {
                $decisions[] = $row;
            }

            return $decisions;
        } finally {
            pg_close($con);
        }
    }

    public function removeDismissed(int $idA, int $idB): void
    {
        [$low, $high] = $this->orderedIds($idA, $idB);
        $con = sql_connect();

        try {
            $this->query(
                $con,
                "DELETE FROM poi_duplicate_decisions
                WHERE poi_id_low = $1
                    AND poi_id_high = $2",
                [$low, $high]
            );
        } finally {
            pg_close($con);
        }
    }

    /**
     * Fusionne $removeId dans $keepId.
     *
     * Une fusion est uniquement autorisée entre deux POI
     * n'ayant aucune source commune.
     */
    public function merge(int $keepId, int $removeId): void
    {
        if ($keepId === $removeId) {
            throw new \InvalidArgumentException(
                "Les deux POI doivent être différents."
            );
        }

        $con = sql_connect();
        pg_query($con, "BEGIN");

        try {
            $result = $this->query(
                $con,
                "SELECT id
                 FROM contents
                 WHERE (id = $1 OR id = $2)
                     AND type = 'poi'
                 FOR UPDATE",
                [$keepId, $removeId]
            );

            if (pg_num_rows($result) !== 2) {
                throw new \RuntimeException(
                    "Un des POI à fusionner n’existe plus."
                );
            }

            $sourcesKeep = $this->getCurrentSources($con, $keepId);
            $sourcesRemove = $this->getCurrentSources($con, $removeId);

            if (empty($sourcesKeep) || empty($sourcesRemove)) {
                throw new \RuntimeException(
                    "Impossible de fusionner un POI sans source identifiée."
                );
            }

            if (array_intersect($sourcesKeep, $sourcesRemove)) {
                throw new \RuntimeException(
                    "Impossible de fusionner deux POI ayant une source en commun."
                );
            }

            // Les commentaires restent sur le contenu conservé.
            $this->query(
                $con,
                "UPDATE content_comments
                 SET content = $1
                 WHERE content = $2",
                [$keepId, $removeId]
            );

            // Rattache toutes les locales du POI supprimé au POI conservé.
            $localesResult = $this->query(
                $con,
                "SELECT
                    source_locale.id AS remove_locale_id,
                    target_locale.id AS keep_locale_id
                 FROM content_locales source_locale
                 LEFT JOIN content_locales target_locale
                    ON target_locale.content_id = $1
                    AND target_locale.locale = source_locale.locale
                 WHERE source_locale.content_id = $2
                 ORDER BY source_locale.id",
                [$keepId, $removeId]
            );

            while ($locale = pg_fetch_assoc($localesResult)) {
                $removeLocaleId = (int)$locale['remove_locale_id'];
                $keepLocaleId = $locale['keep_locale_id'] === null
                    ? null
                    : (int)$locale['keep_locale_id'];

                // La locale n'existe pas encore sur le POI conservé :
                // elle est simplement déplacée avec toutes ses versions.
                if ($keepLocaleId === null) {
                    $this->query(
                        $con,
                        "UPDATE content_locales
                         SET content_id = $1
                         WHERE id = $2",
                        [$keepId, $removeLocaleId]
                    );
                    continue;
                }

                // Les locales existent toutes les deux : on conserve une
                // seule ligne locale sur le POI conservé.

                // Transfère les contributeurs sans créer de doublon.
                $this->query(
                    $con,
                    "INSERT INTO content_contributors (content, contributor)
                     SELECT $1, contributor
                     FROM content_contributors
                     WHERE content = $2
                     ON CONFLICT (content, contributor) DO NOTHING",
                    [$keepLocaleId, $removeLocaleId]
                );

                $this->query(
                    $con,
                    "DELETE FROM content_contributors
                     WHERE content = $1",
                    [$removeLocaleId]
                );

                // La contrainte UNIQUE (version, locale_id) impose des
                // numéros distincts dans la locale conservée.
                $maxResult = $this->query(
                    $con,
                    "SELECT COALESCE(MAX(version), -1) AS max_version
                     FROM content_versions
                     WHERE locale_id = $1",
                    [$keepLocaleId]
                );

                $nextVersion =
                    (int)pg_fetch_assoc($maxResult)['max_version'] + 1;

                $versionsResult = $this->query(
                    $con,
                    "SELECT id
                     FROM content_versions
                     WHERE locale_id = $1
                     ORDER BY version, update_date, id",
                    [$removeLocaleId]
                );

                while ($version = pg_fetch_assoc($versionsResult)) {
                    $this->query(
                        $con,
                        "UPDATE content_versions
                         SET locale_id = $1,
                             version = $2
                         WHERE id = $3",
                        [
                            $keepLocaleId,
                            $nextVersion,
                            (int)$version['id']
                        ]
                    );

                    $nextVersion++;
                }

                // Les versions ont toutes été déplacées vers la locale
                // conservée. On peut supprimer la locale devenue inutile.
                $this->query(
                    $con,
                    "DELETE FROM content_locales
                     WHERE id = $1",
                    [$removeLocaleId]
                );
            }

            // Supprime uniquement l'ancien contenu POI.
            $this->query(
                $con,
                "DELETE FROM contents
                 WHERE id = $1",
                [$removeId]
            );

            pg_query($con, "COMMIT");
        } catch (\Throwable $e) {
            pg_query($con, "ROLLBACK");
            throw $e;
        } finally {
            pg_close($con);
        }
    }

    public function mergeByPermalinks(
        string $keepPermalink,
        string $removePermalink
    ): array {
        $keepPermalink = trim($keepPermalink);
        $removePermalink = trim($removePermalink);

        if ($keepPermalink === '' || $removePermalink === '') {
            throw new \InvalidArgumentException(
                "Les deux permalinks sont obligatoires."
            );
        }

        if ($keepPermalink === $removePermalink) {
            throw new \InvalidArgumentException(
                "Les deux permalinks doivent être différents."
            );
        }

        $con = sql_connect();

        try {
            $permalinks = [
                'keep' => $keepPermalink,
                'remove' => $removePermalink
            ];
            $contentIds = [];

            foreach ($permalinks as $key => $permalink) {
                $result = $this->query(
                    $con,
                    "SELECT id
                    FROM contents
                    WHERE type = 'poi'
                        AND permalink = $1",
                    [$permalink]
                );

                $rows = [];

                while ($row = pg_fetch_assoc($result)) {
                    $rows[] = (int)$row['id'];
                }

                if (count($rows) === 0) {
                    throw new \RuntimeException(
                        "Impossible de trouver le POI "
                        .($key === 'keep' ? 'à conserver' : 'à supprimer')
                        ." avec le permalink « "
                        .htmlspecialchars($permalink, ENT_QUOTES, 'UTF-8')
                        ." »."
                    );
                }

                if (count($rows) > 1) {
                    throw new \RuntimeException(
                        "Le permalink « "
                        .htmlspecialchars($permalink, ENT_QUOTES, 'UTF-8')
                        ." » correspond à plusieurs POI."
                    );
                }

                $contentIds[$key] = $rows[0];
            }
        } finally {
            pg_close($con);
        }

        if ($contentIds['keep'] === $contentIds['remove']) {
            throw new \InvalidArgumentException(
                "Les deux permalinks correspondent au même POI."
            );
        }

        $this->merge(
            $contentIds['keep'],
            $contentIds['remove']
        );

        return [
            'keep_id' => $contentIds['keep'],
            'remove_id' => $contentIds['remove']
        ];
    }

    public function splitSourceVersion(int $contentId, int $sourceVersionId): void
    {
        $con = sql_connect();

        if (pg_query($con, "BEGIN") === false) {
            $error = pg_last_error($con);
            pg_close($con);
            throw new \RuntimeException($error);
        }

        try {
            $contentResult = $this->query(
                $con,
                "SELECT
                    id,
                    permalink,
                    creation_date,
                    is_public,
                    is_commentable,
                    poi_type
                FROM contents
                WHERE id = $1
                    AND type = 'poi'
                FOR UPDATE",
                [$contentId]
            );

            $content = pg_fetch_assoc($contentResult);

            if (!$content) {
                throw new \RuntimeException("Le POI est introuvable.");
            }

            $sourceResult = $this->query(
                $con,
                "SELECT specs.source_id, specs.remote_source_id
                FROM content_versions
                INNER JOIN content_locales
                    ON content_locales.id = content_versions.locale_id
                INNER JOIN content_version_poi_specifications specs
                    ON specs.content_version_id = content_versions.id
                WHERE content_locales.content_id = $1
                    AND content_versions.id = $2
                    AND content_versions.is_archive = FALSE
                    AND specs.source_id IS NOT NULL
                LIMIT 1",
                [$contentId, $sourceVersionId]
            );

            $selectedSource = pg_fetch_assoc($sourceResult);

            if (!$selectedSource) {
                throw new \RuntimeException(
                    "La source sélectionnée n'est plus active sur ce POI."
                );
            }

            $sourceCountResult = $this->query(
                $con,
                "SELECT COUNT(*) AS source_count
                FROM (
                    SELECT
                        specs.source_id,
                        COALESCE(specs.remote_source_id, '') AS remote_source_id
                    FROM content_locales
                    INNER JOIN content_versions
                        ON content_versions.locale_id = content_locales.id
                    INNER JOIN content_version_poi_specifications specs
                        ON specs.content_version_id = content_versions.id
                    WHERE content_locales.content_id = $1
                        AND content_versions.is_archive = FALSE
                        AND specs.source_id IS NOT NULL
                    GROUP BY
                        specs.source_id,
                        COALESCE(specs.remote_source_id, '')
                ) active_sources",
                [$contentId]
            );

            $sourceCount = (int)pg_fetch_assoc($sourceCountResult)['source_count'];

            if ($sourceCount < 2) {
                throw new \RuntimeException(
                    "Ce POI n'a plus plusieurs sources à délier."
                );
            }

            $versionsResult = $this->query(
                $con,
                "SELECT
                    content_versions.id AS version_id,
                    content_versions.locale_id,
                    content_locales.locale,
                    content_locales.author
                FROM content_versions
                INNER JOIN content_locales
                    ON content_locales.id = content_versions.locale_id
                INNER JOIN content_version_poi_specifications specs
                    ON specs.content_version_id = content_versions.id
                WHERE content_locales.content_id = $1
                    AND specs.source_id = $2
                    AND specs.remote_source_id IS NOT DISTINCT FROM $3
                ORDER BY content_versions.version, content_versions.id",
                [
                    $contentId,
                    $selectedSource['source_id'],
                    $selectedSource['remote_source_id']
                ]
            );

            $versions = [];

            while ($row = pg_fetch_assoc($versionsResult)) {
                $versions[] = $row;
            }

            if (empty($versions)) {
                throw new \RuntimeException(
                    "Aucune version n'a été trouvée pour cette source."
                );
            }

            $sourceSuffix = preg_replace(
                '/[^a-zA-Z0-9-]+/',
                '-',
                $selectedSource['source_id']
                    . '-'
                    . ($selectedSource['remote_source_id'] ?? 'source')
            );
            $sourceSuffix = trim((string)$sourceSuffix, '-');

            if ($sourceSuffix === '') {
                $sourceSuffix = 'source';
            }

            $basePermalink = substr(
                $content['permalink'] . '-' . $sourceSuffix,
                0,
                255
            );
            $newPermalink = $basePermalink;
            $suffix = 2;

            while (true) {
                $permalinkResult = $this->query(
                    $con,
                    "SELECT 1 FROM contents WHERE permalink = $1 LIMIT 1",
                    [$newPermalink]
                );

                if (pg_num_rows($permalinkResult) === 0) {
                    break;
                }

                $extra = '-' . $suffix;
                $newPermalink = substr(
                    $basePermalink,
                    0,
                    255 - strlen($extra)
                ) . $extra;
                $suffix++;
            }

            $newContentResult = $this->query(
                $con,
                "INSERT INTO contents (
                    permalink,
                    creation_date,
                    is_public,
                    is_commentable,
                    type,
                    poi_type
                )
                VALUES ($1, $2, $3, $4, 'poi', $5)
                RETURNING id",
                [
                    $newPermalink,
                    $content['creation_date'],
                    $content['is_public'],
                    $content['is_commentable'],
                    $content['poi_type']
                ]
            );

            $newContentId = (int)pg_fetch_assoc($newContentResult)['id'];
            $newLocaleIds = [];

            foreach ($versions as $version) {
                $oldLocaleId = (int)$version['locale_id'];

                if (!isset($newLocaleIds[$oldLocaleId])) {
                    $newLocaleResult = $this->query(
                        $con,
                        "INSERT INTO content_locales (
                            content_id,
                            locale,
                            author
                        )
                        VALUES ($1, $2, $3)
                        RETURNING id",
                        [
                            $newContentId,
                            $version['locale'],
                            $version['author']
                        ]
                    );

                    $newLocaleId =
                        (int)pg_fetch_assoc($newLocaleResult)['id'];
                    $newLocaleIds[$oldLocaleId] = $newLocaleId;

                    $this->query(
                        $con,
                        "INSERT INTO content_contributors (content, contributor)
                        SELECT $1, contributor
                        FROM content_contributors
                        WHERE content = $2
                        ON CONFLICT (content, contributor) DO NOTHING",
                        [$newLocaleId, $oldLocaleId]
                    );
                }

                $this->query(
                    $con,
                    "UPDATE content_versions
                    SET locale_id = $1
                    WHERE id = $2",
                    [
                        $newLocaleIds[$oldLocaleId],
                        (int)$version['version_id']
                    ]
                );
            }

            $this->query(
                $con,
                "DELETE FROM content_contributors
                WHERE content IN (
                    SELECT locale.id
                    FROM content_locales locale
                    WHERE locale.content_id = $1
                        AND NOT EXISTS (
                            SELECT 1
                            FROM content_versions version
                            WHERE version.locale_id = locale.id
                        )
                )",
                [$contentId]
            );

            $this->query(
                $con,
                "DELETE FROM content_locales locale
                WHERE locale.content_id = $1
                    AND NOT EXISTS (
                        SELECT 1
                        FROM content_versions version
                        WHERE version.locale_id = locale.id
                    )",
                [$contentId]
            );

            if (pg_query($con, "COMMIT") === false) {
                throw new \RuntimeException(pg_last_error($con));
            }
        } catch (\Throwable $e) {
            pg_query($con, "ROLLBACK");
            throw $e;
        } finally {
            pg_close($con);
        }
    }

    private function orderedIds(int $idA, int $idB): array
    {
        if ($idA === $idB || $idA < 1 || $idB < 1) {
            throw new \InvalidArgumentException("Identifiants de POI invalides.");
        }

        return $idA < $idB ? [$idA, $idB] : [$idB, $idA];
    }

    private function nameSimilarity(?string $nameA, ?string $nameB): float
    {
        $a = $this->normalizeName($nameA);
        $b = $this->normalizeName($nameB);

        if ($a === '' || $b === '') {
            return 0.0;
        }

        $maxLength = max(strlen($a), strlen($b));

        return $maxLength === 0
            ? 0.0
            : 1 - (levenshtein($a, $b) / $maxLength);
    }

    private function normalizeName(?string $name): string
    {
        $name = trim((string)$name);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);

        if ($ascii !== false) {
            $name = $ascii;
        }

        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9]+/', '', $name);

        return $name ?? '';
    }
}