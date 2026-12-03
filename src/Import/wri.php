<?php

namespace Kabano\Import;

use Kabano\Poi;
use Exception;

require_once($config['models_folder']."d.poi.php");
require_once($config['includes_folder']."poi_types.struct.php");

class WriFetcher
{
    private string $url;

    public function __construct(
        string $url = 'https://www.refuges.info/api/bbox?detail=complet&nb_points=all'
    ) {
        $this->url = $url;
    }

    public function fetchAll(): array
    {
        $json = $this->download($this->url);

        $data = json_decode($json, true);

        if ($data === null) {
            throw new Exception(
                'JSON invalide reçu depuis refuges.info : ' . json_last_error_msg()
            );
        }

        return $data;
    }

    private function download(string $url): string
    {
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'KabanoBot/1.0 (+https://kabano.org)',
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            throw new Exception("Erreur réseau lors du téléchargement : $error");
        }

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($status < 200 || $status >= 300) {
            throw new Exception("HTTP $status reçu depuis $url");
        }

        return $response;
    }
}

class WriMapper
{
    private array $poi_types;

    public function __construct()
    {
        global $poi_types;
        $this->poi_types = $poi_types;
    }

    public function map(array $raw): Poi
    {
        if (!isset($raw['properties']) || !isset($raw['geometry'])) {
            throw new Exception("Feature GeoJSON invalide");
        }

        $p = $raw['properties'];
        $g = $raw['geometry'];

        // Type WRI (structure confirmée)
        $wriTypeId = $p['type']['id'] ?? null;

        // Filtrage strict
        $poiType = $this->mapTypeFromWriId((int)$wriTypeId);
        if ($poiType === null) {
            throw new Exception("Type WRI non supporté : $wriTypeId");
        }
        // Si WRI indique "manque un mur", on force le type en basic_hut
        if (($p['info_comp']['manque_un_mur']['valeur'] ?? '') === 'Oui') {
            $poiType = 'basic_hut';
        }

        $poi = new Poi();

        $poi->source_id = 'wri';
        $poi->remote_source_id = $p['id'];

        $poi->name = $p['nom'] ?? '—';
        $poi->permalink = $this->slugify($poi->name);

        $poi->poi_type = $poiType;

        // Coordonnées
        $poi->lat = $g['coordinates'][1] ?? null;
        $poi->lon = $g['coordinates'][0] ?? null;
        $poi->ele = $p['coord']['alt'] ?? 0;

        $poi->locale = 'fr_FR';
        $poi->is_commentable = true;

        // Paramètres JSON conformes à ton modèle
        $poi->parameters = json_encode(
            $this->buildParameters($poiType, $p),
            JSON_UNESCAPED_UNICODE
        );

        return $poi;
    }

    private function mapTypeFromWriId(int $id): ?string
    {
        return match ($id) {
            10 => 'alpine_hut',      // refuge gardé
            7  => 'wilderness_hut',  // cabane non gardée
            9  => 'halt',            // gîte d'étape
            default => null
        };
    }

    private function cleanValue($value): string
    {
        if (!is_string($value)) return '';
        $value = strip_tags(str_replace(['[b]', '[/b]'], '', $value));
        return trim($value);
    }

    private function isYes($value): int
    {
        // Nettoyage des balises WRI
        $clean = strip_tags(str_replace(['[b]', '[/b]'], '', (string)$value));
        $clean = trim($clean);

        return match ($clean) {
            'Oui' => 2,
            'Non' => 0,
            'Inconnu' => 1,
            default => -1
        };
    }

    private function buildParameters(string $poi_type, array $p): array
    {
        $fields = $this->poi_types[$poi_type][5];
        $params = [];

        foreach ($fields as $key => $label) {
            switch (true) {
                case str_starts_with($key, 't_'):
                    $value = match ($key) {
                        't_owner' => $p['proprio']['valeur'] ?? '',
                        't_access' => $p['acces']['valeur'] ?? '',
                        't_description' => $p['remarque']['valeur'] ?? '',
                        default => '',
                    };
                    $params[$key] = $this->bbcodeToMarkdown($value);
                    break;

                case str_starts_with($key, 'b_'):
                    $params[$key] = $this->guessBoolean($key, $p);
                    break;

                case str_starts_with($key, 'n_'):
                    $params[$key] = $this->guessNumeric($key, $p);
                    break;

                case str_starts_with($key, 'l_'):
                    $params[$key] = null; // Non géré par WRI
                    break;

                default:
                    $params[$key] = '';
            }
        }

        return $params;
    }

    private function bbcodeToMarkdown($value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $value = preg_replace(
            '/<br\s*\/?>/i',
            "\n",
            $value
        );

        $value = strip_tags($value);

        // Convertit les liens BBCode seulement si leur URL utilise HTTP ou HTTPS.
        $value = preg_replace_callback(
            '/\[url(?:=([^\]]+))?\](.*?)\[\/url\]/is',
            static function (array $matches): string {
                $url = trim(
                    $matches[1] !== ''
                        ? $matches[1]
                        : strip_tags($matches[2])
                );
                $label = trim($matches[2]);

                if (
                    !filter_var($url, FILTER_VALIDATE_URL)
                    || !preg_match('/^https?:\/\//i', $url)
                ) {
                    return $label !== '' ? $label : $url;
                }

                $url = str_replace(
                    ['(', ')', ' '],
                    ['%28', '%29', '%20'],
                    $url
                );

                if ($label === '') {
                    $label = $url;
                }

                $label = str_replace(
                    ['\\', ']'],
                    ['\\\\', '\\]'],
                    $label
                );

                return '[' . $label . '](<' . $url . '>)';
            },
            $value
        );

        // Conversions des mises en forme usuelles.
        $value = preg_replace('/\[b\](.*?)\[\/b\]/is', '**$1**', $value);
        $value = preg_replace('/\[i\](.*?)\[\/i\]/is', '*$1*', $value);
        $value = preg_replace('/\[s\](.*?)\[\/s\]/is', '~~$1~~', $value);

        // Markdown n'a pas d'équivalent standard à l'underline.
        $value = preg_replace('/\[\/?u\]/i', '', $value);

        // Transforme les citations en blocs Markdown.
        $value = preg_replace_callback(
            '/\[quote(?:=[^\]]*)?\](.*?)\[\/quote\]/is',
            static function (array $matches): string {
                $lines = preg_split('/\r\n|\r|\n/', trim($matches[1]));

                return "\n\n> " . implode(
                    "\n> ",
                    $lines === false ? [] : $lines
                ) . "\n\n";
            },
            $value
        );

        // Transforme les éléments de liste BBCode en puces Markdown.
        $value = preg_replace('/\[\*\]|\[li\]/i', "\n- ", $value);
        $value = preg_replace('/\[\/li\]/i', "\n", $value);
        $value = preg_replace('/\[\/?list(?:=[^\]]*)?\]/i', "\n", $value);

        // Retire les balises BBCode restantes, en gardant leur contenu.
        $value = preg_replace('/\[[\/!]?[a-z][^\]]*\]/i', '', $value);

        // Normalise les fins de ligne et les convertit en sauts Markdown explicites.
        $value = preg_replace("/\r\n?/", "\n", $value);
        $value = preg_replace('/(?<=\S)\n/', "  \n", $value);

        return trim((string)$value);
    }

    private function guessBoolean(string $key, array $p): int
    {
        $etatId = $p['etat']['id'] ?? '';

        return match ($key) {
            'b_usable' =>
                in_array($etatId, ['detruit', 'fermeture'], true) ? 2 : 0,
            'b_water'     => $this->isYes($p['info_comp']['eau']['valeur'] ?? ''),
            'b_wood'      => $this->isYes($p['info_comp']['bois']['valeur'] ?? ''),
            'b_cover'     => $this->isYes($p['info_comp']['couvertures']['valeur'] ?? ''),
            'b_toilet'    => $this->isYes($p['info_comp']['latrines']['valeur'] ?? ''),
            'b_fireplace' => max(
                $this->isYes($p['info_comp']['cheminee']['valeur'] ?? ''),
                $this->isYes($p['info_comp']['poele']['valeur'] ?? '')
            ),
            'b_key' =>
                $etatId === 'cle_a_recuperer' ? 2 : 0,
            default => -1,
        };
    }

    private function guessNumeric(string $key, array $p): ?int
    {
        $raw = match ($key) {
            'n_bed'        => $p['places']['valeur'] ?? null,
            'n_mattress'   => $p['info_comp']['places_matelas']['valeur'] ?? null,
            'n_bed_winter' => null, // WRI ne fournit pas
            default        => null,
        };

        if (!is_numeric($raw)) {
            return null;
        }

        return (int)$raw;
    }

    private function slugify(string $text): string
    {
        $text = iconv('UTF-8', 'ASCII//TRANSLIT', $text);
        $text = preg_replace('/[^a-zA-Z0-9]+/', '-', $text);
        return strtolower(trim($text, '-'));
    }
}

class WriImporter
{
    private WriFetcher $fetcher;
    private WriMapper $mapper;

    public function __construct()
    {
        $this->fetcher = new WriFetcher();
        $this->mapper = new WriMapper();
    }

    public function importAll(bool $dryRun = false): array
    {
        $geojson = $this->fetcher->fetchAll();

        if (!isset($geojson['features']) || !is_array($geojson['features'])) {
            throw new Exception("Format GeoJSON inattendu");
        }

        $created = 0;
        $updated = 0;

        foreach ($geojson['features'] as $raw) {
            try {
                $incomingPoi = $this->mapper->map($raw);
            } catch (\Exception $e) {
                continue;
            }

            $wriPoi = new Poi();

            // Identification principale : source WRI + identifiant distant.
            if ($wriPoi->checkLatestSourceVersionByRemoteId(
                'wri',
                (string)$incomingPoi->remote_source_id,
                true
            )) {
                if (!$this->hasWriDataChanged($wriPoi, $incomingPoi)) {
                    continue;
                }

                if (!$dryRun) {
                    $incomingPoi->content_id = $wriPoi->content_id;
                    $incomingPoi->locale_id = $wriPoi->locale_id;
                    $this->saveWriVersion($incomingPoi);
                }

                $updated++;
                continue;
            }

            // Aucun POI WRI avec cet identifiant distant.
            // Si le permalink est libre, créer un nouveau POI.
            $existingPoi = new Poi();

            if (!$existingPoi->checkPermalink(
                $incomingPoi->permalink,
                1
            )) {
                if (!$dryRun) {
                    $incomingPoi->insert();
                }

                $created++;
                continue;
            }

            // Le permalink existe déjà sous une autre source ou avec
            // un autre identifiant WRI : générer un permalink unique.
            $incomingPoi->permalink = $this->makeUniquePermalink(
                $incomingPoi->permalink
            );

            $existingPoi = new Poi();

            if (!$existingPoi->checkPermalink(
                $incomingPoi->permalink,
                1
            )) {
                if (!$dryRun) {
                    $incomingPoi->insert();
                }

                $created++;
                continue;
            }

            // Sécurité : ne jamais rattacher deux identifiants WRI
            // différents au même contenu.
            continue;
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'total' => count($geojson['features']),
        ];
    }

    public function importBatch(
        array $features,
        int $offset,
        int $batchSize,
        bool $dryRun = false
    ): array {
        $created = 0;
        $updated = 0;
        $total = count($features);
        $end = min($offset + $batchSize, $total);

        for ($index = $offset; $index < $end; $index++) {
            $raw = $features[$index];

            try {
                $incomingPoi = $this->mapper->map($raw);
            } catch (\Exception $e) {
                continue;
            }

            $wriPoi = new Poi();

            if ($wriPoi->checkLatestSourceVersionByRemoteId(
                'wri',
                (string)$incomingPoi->remote_source_id,
                true
            )) {
                if (!$this->hasWriDataChanged($wriPoi, $incomingPoi)) {
                    continue;
                }

                if (!$dryRun) {
                    $incomingPoi->content_id = $wriPoi->content_id;
                    $incomingPoi->locale_id = $wriPoi->locale_id;
                    $this->saveWriVersion($incomingPoi);
                }

                $updated++;
                continue;
            }

            $existingPoi = new Poi();

            if (!$existingPoi->checkPermalink(
                $incomingPoi->permalink,
                1
            )) {
                if (!$dryRun) {
                    $incomingPoi->insert();
                }

                $created++;
                continue;
            }

            $incomingPoi->permalink = $this->makeUniquePermalink(
                $incomingPoi->permalink
            );

            $existingPoi = new Poi();

            if (!$existingPoi->checkPermalink(
                $incomingPoi->permalink,
                1
            )) {
                if (!$dryRun) {
                    $incomingPoi->insert();
                }

                $created++;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'processed' => $end,
            'total' => $total,
            'done' => $end >= $total
        ];
    }

    private function makeUniquePermalink(string $permalink): string
    {
        $uniquePermalink = $permalink;
        $suffix = 2;

        while (true) {
            $existingPoi = new Poi();

            if (!$existingPoi->checkPermalink($uniquePermalink, 1)) {
                return $uniquePermalink;
            }

            $uniquePermalink = $permalink.'-'.$suffix;
            $suffix++;
        }
    }

    private function hasWriDataChanged(Poi $existingPoi, Poi $incomingPoi): bool
    {
        $existingParameters = $existingPoi->parameters;

        if (!is_array($existingParameters)) {
            $existingParameters = json_decode(
                (string)$existingParameters,
                true
            );
        }

        $incomingParameters = json_decode(
            (string)$incomingPoi->parameters,
            true
        );

        if (!is_array($existingParameters)) {
            $existingParameters = [];
        }

        if (!is_array($incomingParameters)) {
            $incomingParameters = [];
        }

        $sameValue = static function ($a, $b): bool {
            if ($a === null || $b === null) {
                return $a === $b;
            }

            if (is_numeric($a) && is_numeric($b)) {
                return (float)$a === (float)$b;
            }

            return (string)$a === (string)$b;
        };

        return
            !$sameValue($existingPoi->name, $incomingPoi->name)
            || !$sameValue($existingPoi->poi_type, $incomingPoi->poi_type)
            || !$sameValue(
                $existingPoi->remote_source_id,
                $incomingPoi->remote_source_id
            )
            || $existingParameters != $incomingParameters
            || !$sameValue($existingPoi->lat, $incomingPoi->lat)
            || !$sameValue($existingPoi->lon, $incomingPoi->lon)
            || !$sameValue($existingPoi->ele, $incomingPoi->ele);
    }

    private function saveWriVersion(Poi $poi): void
    {
        global $user;

        if (
            !$poi->content_id
            || !$poi->locale_id
            || $poi->source_id !== 'wri'
        ) {
            throw new \RuntimeException(
                "Impossible de créer une version WRI sans identifiants valides."
            );
        }

        $con = \Kabano\sql_connect();

        if (pg_query($con, "BEGIN") === false) {
            $error = pg_last_error($con);
            pg_close($con);
            throw new \RuntimeException($error);
        }

        try {
            // Verrouiller la locale pour éviter deux versions simultanées.
            $localeResult = pg_query_params(
                $con,
                "SELECT id
                 FROM content_locales
                 WHERE id = $1
                 FOR UPDATE",
                [$poi->locale_id]
            );

            if (
                $localeResult === false
                || pg_num_rows($localeResult) !== 1
            ) {
                throw new \RuntimeException(
                    "Locale du POI introuvable."
                );
            }

            // Archiver uniquement les versions WRI actives.
            // Les versions actives des autres sources restent intactes.
            $archiveResult = pg_query_params(
                $con,
                "UPDATE content_versions
                 SET is_archive = TRUE
                 WHERE locale_id = $1
                   AND is_archive = FALSE
                   AND id IN (
                       SELECT specs.content_version_id
                       FROM content_version_poi_specifications specs
                       WHERE specs.source_id = 'wri'
                   )",
                [$poi->locale_id]
            );

            if ($archiveResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

            $maxResult = pg_query_params(
                $con,
                "SELECT COALESCE(MAX(version), -1) AS max_version
                 FROM content_versions
                 WHERE locale_id = $1",
                [$poi->locale_id]
            );

            if ($maxResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

            $nextVersion =
                (int)pg_fetch_assoc($maxResult)['max_version'] + 1;

            $versionResult = pg_query_params(
                $con,
                "INSERT INTO content_versions
                    (version, update_date, is_archive, name, content, locale_id)
                 VALUES ($1, $2, FALSE, $3, $4, $5)
                 RETURNING id",
                [
                    $nextVersion,
                    date('r'),
                    $poi->name,
                    $poi->parameters,
                    $poi->locale_id
                ]
            );

            if ($versionResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

            $poi->version_id = pg_fetch_assoc($versionResult)['id'];
            $poi->version = $nextVersion;

            $specResult = pg_query_params(
                $con,
                "INSERT INTO content_version_poi_specifications
                    (content_version_id, geom, source_id, remote_source_id)
                 VALUES (
                    $1,
                    ST_SetSRID(ST_MakePoint($2, $3, $4), 4326),
                    'wri',
                    $5
                 )",
                [
                    $poi->version_id,
                    $poi->lon,
                    $poi->lat,
                    $poi->ele ?? 0,
                    $poi->remote_source_id
                ]
            );

            if ($specResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

            $contentResult = pg_query_params(
                $con,
                "UPDATE contents
                 SET is_commentable = $1,
                     poi_type = $2
                 WHERE id = $3",
                [
                    $poi->is_commentable ? 't' : 'f',
                    $poi->poi_type,
                    $poi->content_id
                ]
            );

            if ($contentResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

            $contributorResult = pg_query_params(
                $con,
                "INSERT INTO content_contributors (content, contributor)
                 VALUES ($1, $2)
                 ON CONFLICT (content, contributor) DO NOTHING",
                [$poi->locale_id, $user->id]
            );

            if ($contributorResult === false) {
                throw new \RuntimeException(pg_last_error($con));
            }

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
}
