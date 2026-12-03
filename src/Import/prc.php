<?php

namespace Kabano\Import;

use Kabano\Poi;
use Exception;

require_once($config['models_folder']."d.poi.php");
require_once($config['includes_folder']."poi_types.struct.php");

class PrcFetcher
{
	private string $url;

	public function __construct(
		string $url = 'https://www.pyrenees-refuges.com/api.php?format=geojson'
	) {
		$this->url = $url;
	}

	public function fetchAll(): array
	{
		$json = $this->download($this->url);
		$data = json_decode($json, true);

		if (!is_array($data)) {
			throw new Exception(
				'JSON invalide reçu depuis Pyrenees-refuges : '
				. json_last_error_msg()
			);
		}

		return $data;
	}

	private function download(string $url): string
	{
		$ch = curl_init($url);

		if ($ch === false) {
			throw new Exception(
				'Impossible d’initialiser la requête vers Pyrenees-refuges.'
			);
		}

		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_USERAGENT => 'KabanoBot/1.0 (+https://kabano.org)',
		]);

		$response = curl_exec($ch);

		if ($response === false) {
			$error = curl_error($ch);
			unset($ch);

			throw new Exception(
				"Erreur réseau lors du téléchargement : $error"
			);
		}

		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		unset($ch);

		if ($status < 200 || $status >= 300) {
			throw new Exception(
				"HTTP $status reçu depuis $url"
			);
		}

		return $response;
	}
}

class PrcMapper
{
	private array $poi_types;

	public function __construct()
	{
		global $poi_types;
		$this->poi_types = $poi_types;
	}

	public function map(array $raw): Poi
	{
		if (
			!isset($raw['properties'])
			|| !is_array($raw['properties'])
			|| !isset($raw['geometry'])
			|| !is_array($raw['geometry'])
		) {
			throw new Exception('Feature GeoJSON invalide.');
		}

		$p = $raw['properties'];
		$g = $raw['geometry'];
		$coordinates = $g['coordinates'] ?? null;

		if (
			!is_array($coordinates)
			|| !isset($coordinates[0], $coordinates[1])
			|| !is_numeric($coordinates[0])
			|| !is_numeric($coordinates[1])
		) {
			throw new Exception('Coordonnées GeoJSON invalides.');
		}

		$remoteId = $p['gid'] ?? null;

		if (!is_numeric($remoteId)) {
			throw new Exception('Identifiant PRC absent ou invalide.');
		}

		$typeId = filter_var(
			$p['type_lieu'] ?? null,
			FILTER_VALIDATE_INT
		);

		$poiType = $this->mapTypeFromPrcId($typeId);

		if ($poiType === null) {
			throw new Exception(
				'Type PRC non supporté : '
				. (string)($p['type_lieu'] ?? 'inconnu')
			);
		}

		$poi = new Poi();

		$poi->source_id = 'prc';
		$poi->remote_source_id = (string)$remoteId;
		$poi->name = trim((string)($p['name'] ?? '—'));

		if ($poi->name === '') {
			$poi->name = '—';
		}

		$poi->permalink = $this->slugify($poi->name);

		if ($poi->permalink === '') {
			$poi->permalink = 'prc-' . $remoteId;
		}

		$poi->poi_type = $poiType;
		$poi->lon = (float)$coordinates[0];
		$poi->lat = (float)$coordinates[1];
		$poi->ele = is_numeric($p['altitude'] ?? null)
			? (int)$p['altitude']
			: 0;
		$poi->locale = 'fr_FR';
		$poi->is_commentable = true;

		$parameters = $this->buildParameters(
			$poiType,
			$typeId,
			$p
		);

		$poi->parameters = json_encode(
			$parameters,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		if ($poi->parameters === false) {
			throw new Exception(
				'Impossible d’encoder les paramètres du POI PRC.'
			);
		}

		return $poi;
	}

	private function mapTypeFromPrcId(?int $id): ?string
	{
		return match ($id) {
			1, 2, 3 => 'wilderness_hut',
			4, 7 => 'basic_hut',
			5, 6 => 'alpine_hut',
			default => null,
		};
	}

	private function buildParameters(
		string $poiType,
		?int $typeId,
		array $p
	): array {
		$fields = $this->poi_types[$poiType][5] ?? [];
		$description = $this->cleanText($p['descriptif'] ?? '');
		$capacitySummer = $this->firstNumber($p['cap_ete'] ?? null);
		$capacityWinter = $this->firstNumber($p['cap_hiver'] ?? null);
		$params = [];

		foreach ($fields as $key => $label) {
			switch ($key) {
				case 't_owner':
				case 't_access':
					$params[$key] = '';
					break;

				case 't_description':
					$params[$key] = $description;
					break;

				case 'b_usable':
					$params[$key] = match ($typeId) {
						1, 7 => 2,
						2, 4 => 0,
						3 => 1,
						default => -1,
					};
					break;

				case 'n_bed':
					$params[$key] = $capacitySummer;
					break;

				case 'n_bed_winter':
					$params[$key] = $capacityWinter;
					break;

				case 'n_mattress':
					$params[$key] = null;
					break;

				case 'b_key':
				case 'b_cover':
				case 'b_water':
				case 'b_wood':
				case 'b_fireplace':
				case 'b_toilet':
					$params[$key] = -1;
					break;

				case 'l_website':
					$params[$key] = null;
					break;

				default:
					$params[$key] = str_starts_with($key, 'n_')
						? null
						: (str_starts_with($key, 'b_') ? -1 : '');
					break;
			}
		}

		return $params;
	}

	private function firstNumber($value): ?int
	{
		if (!is_string($value) && !is_numeric($value)) {
			return null;
		}

		if (!preg_match('/\d+/', (string)$value, $matches)) {
			return null;
		}

		return (int)$matches[0];
	}

	private function cleanText($value): string
	{
		if (!is_string($value)) {
			return '';
		}

		$value = preg_replace(
			'/<br\s*\/?>/i',
			"\n",
			$value
		);

		$value = html_entity_decode(
			$value,
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		$value = strip_tags($value);
		$value = preg_replace("/[ \t]+\n/", "\n", $value);

		return trim($value);
	}

	private function slugify(string $text): string
	{
		$ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

		if ($ascii === false) {
			$ascii = $text;
		}

		$slug = preg_replace('/[^a-zA-Z0-9]+/', '-', $ascii);

		return strtolower(trim((string)$slug, '-'));
	}
}

class PrcImporter
{
	private PrcFetcher $fetcher;
	private PrcMapper $mapper;

	public function __construct()
	{
		$this->fetcher = new PrcFetcher();
		$this->mapper = new PrcMapper();
	}

	public function importAll(bool $dryRun = false): array
	{
		$geojson = $this->fetcher->fetchAll();

		if (
			!isset($geojson['features'])
			|| !is_array($geojson['features'])
		) {
			throw new Exception(
				'Format GeoJSON inattendu reçu depuis Pyrenees-refuges.'
			);
		}

		$created = 0;
		$updated = 0;

		foreach ($geojson['features'] as $raw) {
			try {
				if (!is_array($raw)) {
					continue;
				}

				$incomingPoi = $this->mapper->map($raw);
			} catch (\Throwable $e) {
				continue;
			}

			$existingPoi = new Poi();

			if ($existingPoi->checkLatestSourceVersionByRemoteId(
				'prc',
				(string)$incomingPoi->remote_source_id,
				true
			)) {
				if (!$this->hasPrcDataChanged(
					$existingPoi,
					$incomingPoi
				)) {
					continue;
				}

				if (!$dryRun) {
					$incomingPoi->content_id = $existingPoi->content_id;
					$incomingPoi->locale_id = $existingPoi->locale_id;
					$this->savePrcVersion($incomingPoi);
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
			'total' => count($geojson['features']),
		];
	}

	public function importBatch(
		array $features,
		int $offset = 0,
		bool $dryRun = false
	): array {
		$created = 0;
		$updated = 0;

		foreach ($features as $raw) {
			try {
				if (!is_array($raw)) {
					continue;
				}

				$incomingPoi = $this->mapper->map($raw);
			} catch (\Throwable $e) {
				continue;
			}

			$existingPoi = new Poi();

			if ($existingPoi->checkLatestSourceVersionByRemoteId(
				'prc',
				(string)$incomingPoi->remote_source_id,
				true
			)) {
				if (!$this->hasPrcDataChanged(
					$existingPoi,
					$incomingPoi
				)) {
					continue;
				}

				if (!$dryRun) {
					$incomingPoi->content_id = $existingPoi->content_id;
					$incomingPoi->locale_id = $existingPoi->locale_id;
					$this->savePrcVersion($incomingPoi);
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
			'processed' => count($features),
			'offset' => $offset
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

			$uniquePermalink = $permalink . '-' . $suffix;
			$suffix++;
		}
	}

	private function hasPrcDataChanged(
		Poi $existingPoi,
		Poi $incomingPoi
	): bool {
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

		$sameValue = static function ($a, $b) use (&$sameValue): bool {
			if (is_array($a) && is_array($b)) {
				if (count($a) !== count($b)) {
					return false;
				}

				ksort($a);
				ksort($b);

				foreach ($a as $key => $value) {
					if (
						!array_key_exists($key, $b)
						|| !$sameValue($value, $b[$key])
					) {
						return false;
					}
				}

				return true;
			}

			if ($a === null || $b === null) {
				return $a === $b;
			}

			if (is_numeric($a) && is_numeric($b)) {
				return (float)$a === (float)$b;
			}

			return (string)$a === (string)$b;
		};

		$sameCoordinate = static function ($a, $b): bool {
			if (!is_numeric($a) || !is_numeric($b)) {
				return $a === $b;
			}

			return abs((float)$a - (float)$b) <= 0.00000001;
		};

		return
			!$sameValue($existingPoi->name, $incomingPoi->name)
			|| !$sameValue($existingPoi->poi_type, $incomingPoi->poi_type)
			|| !$sameValue(
				$existingPoi->remote_source_id,
				$incomingPoi->remote_source_id
			)
			|| !$sameValue($existingParameters, $incomingParameters)
			|| !$sameCoordinate($existingPoi->lat, $incomingPoi->lat)
			|| !$sameCoordinate($existingPoi->lon, $incomingPoi->lon)
			|| !$sameValue($existingPoi->ele, $incomingPoi->ele);
	}

	private function savePrcVersion(Poi $poi): void
	{
		global $user;

		if (
			!$poi->content_id
			|| !$poi->locale_id
			|| $poi->source_id !== 'prc'
		) {
			throw new \RuntimeException(
				"Impossible de créer une version PRC sans identifiants valides."
			);
		}

		$con = \Kabano\sql_connect();

		if (pg_query($con, 'BEGIN') === false) {
			$error = pg_last_error($con);
			pg_close($con);
			throw new \RuntimeException($error);
		}

		try {
			$localeResult = pg_query_params(
				$con,
				'SELECT id
				 FROM content_locales
				 WHERE id = $1
				 FOR UPDATE',
				[$poi->locale_id]
			);

			if (
				$localeResult === false
				|| pg_num_rows($localeResult) !== 1
			) {
				throw new \RuntimeException(
					'Locale du POI introuvable.'
				);
			}

			$archiveResult = pg_query_params(
				$con,
				"UPDATE content_versions
				 SET is_archive = TRUE
				 WHERE locale_id = $1
				   AND is_archive = FALSE
				   AND id IN (
					   SELECT specs.content_version_id
					   FROM content_version_poi_specifications specs
					   WHERE specs.source_id = 'prc'
				   )",
				[$poi->locale_id]
			);

			if ($archiveResult === false) {
				throw new \RuntimeException(pg_last_error($con));
			}

			$maxResult = pg_query_params(
				$con,
				'SELECT COALESCE(MAX(version), -1) AS max_version
				 FROM content_versions
				 WHERE locale_id = $1',
				[$poi->locale_id]
			);

			if ($maxResult === false) {
				throw new \RuntimeException(pg_last_error($con));
			}

			$nextVersion =
				(int)pg_fetch_assoc($maxResult)['max_version'] + 1;

			$versionResult = pg_query_params(
				$con,
				'INSERT INTO content_versions
					(version, update_date, is_archive, name, content, locale_id)
				 VALUES ($1, $2, FALSE, $3, $4, $5)
				 RETURNING id',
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
					'prc',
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
				'UPDATE contents
				 SET is_commentable = $1,
				     poi_type = $2
				 WHERE id = $3',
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
				'INSERT INTO content_contributors (content, contributor)
				 VALUES ($1, $2)
				 ON CONFLICT (content, contributor) DO NOTHING',
				[$poi->locale_id, $user->id]
			);

			if ($contributorResult === false) {
				throw new \RuntimeException(pg_last_error($con));
			}

			if (pg_query($con, 'COMMIT') === false) {
				throw new \RuntimeException(pg_last_error($con));
			}
		} catch (\Throwable $e) {
			pg_query($con, 'ROLLBACK');
			throw $e;
		} finally {
			pg_close($con);
		}
	}
}