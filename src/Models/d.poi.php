<?php

namespace Kabano;

/**********************************************************
***********************************************************
**  
**  This class is to manage a poi object
**  
***********************************************************
**********************************************************/

require_once($config['third_folder']."Md/MarkdownExtra.inc.php");
require_once($config['includes_folder']."poi_types.struct.php");
require_once($config['includes_folder']."database.php");

// Objet représentant un point d'intérêt.
class Poi
{
	public $content_id = NULL;
	public $locale_id = NULL;
	public $source_id = NULL;
	public $version_id = NULL;
	public $permalink = NULL;
	public $version = 0;
	public $locale = 0;
	public $creation_date = NULL;
	public $update_date = NULL;
	public $author = NULL;
	public $is_public = NULL;
	public $is_archive = NULL; // Means destroyed for a POI
	public $is_commentable = NULL;
	public $type = "poi";
	public $poi_type = NULL;
	public $name = NULL;
	public $source = NULL;
	public $remote_source_id = NULL;
	public $parameters = NULL;
	public $sources = [];
	public $history_index = null;

	public $lat;
	public $lon;
	public $ele;
	public $author_name;

	private function decodeJsonArray($value) {
		if ($value === null || $value === '') {
			return [];
		}

		// Les paramètres sont stockés en JSON.
		$decoded = json_decode($value, true);
		if (!is_array($decoded)) {
			return [];
		}

		return $decoded;
	}

	/*****
	** Checks if a page at this URL exists and return the ID
	*****/
	public function checkPermalink(
	    $permalink,
	    $withArchive = 0,
	    $elementNb = 0
	) {
	    $con = sql_connect();

	    $query = "SELECT
	        content_versions.id AS version_id,
	        content_versions.version,
	        content_versions.update_date,
	        content_versions.is_archive,
	        content_versions.name,
	        content_versions.content AS parameters,

	        contents.id AS content_id,
	        contents.permalink,
	        contents.creation_date,
	        contents.is_public,
	        contents.is_commentable,
	        contents.type,
	        contents.poi_type,

	        content_locales.id AS locale_id,
	        content_locales.locale,
	        content_locales.author,

	        specs.source_id,
	        specs.remote_source_id,
	        ST_X(specs.geom) AS lon,
	        ST_Y(specs.geom) AS lat,
	        ST_Z(specs.geom) AS ele,

	        sources.display_name AS source

	        FROM contents
	        INNER JOIN content_locales
	            ON contents.id = content_locales.content_id
	        INNER JOIN content_versions
	            ON content_locales.id = content_versions.locale_id
	        LEFT JOIN content_version_poi_specifications specs
	            ON specs.content_version_id = content_versions.id
	        LEFT JOIN sources
	            ON sources.id = specs.source_id

	        WHERE contents.permalink = $1
	          AND contents.type = 'poi'";

	    if ($withArchive == 0) {
	        $query .= " AND content_versions.is_archive = FALSE
	                    AND contents.is_public = TRUE";
	    }

	    $query .= " ORDER BY content_versions.update_date DESC
	                LIMIT 1 OFFSET $2";

	    pg_prepare($con, "poi_check_permalink", $query)
	        or die ("Cannot prepare statement\n");

	    $result = pg_execute(
	        $con,
	        "poi_check_permalink",
	        [$permalink, $elementNb]
	    ) or die ("Cannot execute statement\n");

	    pg_close($con);

	    if (pg_num_rows($result) == 1) {
	        $row = pg_fetch_assoc($result);
	        $this->populate($row);
	        return true;
	    }

	    return false;
	}

	/*****
	** Populate the object using its ID
	*****/
	public function populate($row) {
		if (!is_array($row)) {
			return;
		}

		// Décode les paramètres JSON et mappe les champs.
		$decodedParameters = null;
		if (array_key_exists('parameters', $row)) {
			$decodedParameters = $this->decodeJsonArray($row['parameters']);
		}

		if (array_key_exists('content_id', $row)) {
			$this->content_id = $row['content_id'];
		}
		if (array_key_exists('locale_id', $row)) {
			$this->locale_id = $row['locale_id'];
		}
		if (array_key_exists('source_id', $row)) {
			$this->source_id = $row['source_id'];
		}
		if (array_key_exists('version_id', $row)) {
			$this->version_id = $row['version_id'];
		}
		if (array_key_exists('permalink', $row)) {
			$this->permalink = $row['permalink'];
		}
		if (array_key_exists('version', $row)) {
			$this->version = $row['version'];
		}
		if (array_key_exists('locale', $row)) {
			$this->locale = $row['locale'];
		}
		if (array_key_exists('creation_date', $row)) {
			$this->creation_date = $row['creation_date'];
		}
		if (array_key_exists('update_date', $row)) {
			$this->update_date = $row['update_date'];
		}
		if (array_key_exists('author', $row)) {
			$this->author = $row['author'];
		}
		if (array_key_exists('is_public', $row)) {
			$this->is_public = $row['is_public'];
		}
		if (array_key_exists('is_archive', $row)) {
			$this->is_archive = $row['is_archive'];
		}
		if (array_key_exists('is_commentable', $row)) {
			$this->is_commentable = $row['is_commentable'];
		}
		if (array_key_exists('type', $row)) {
			$this->type = $row['type'];
		}
		if (array_key_exists('poi_type', $row)) {
			$this->poi_type = $row['poi_type'];
		}
		if (array_key_exists('name', $row)) {
			$this->name = $row['name'];
		}
		if ($decodedParameters !== null) {
			$this->parameters = $decodedParameters;
		}
		if (array_key_exists('lon', $row)) {
			$this->lon = $row['lon'];
		}
		if (array_key_exists('lat', $row)) {
			$this->lat = $row['lat'];
		}
		if (array_key_exists('ele', $row)) {
			$this->ele = $row['ele'];
		}
		if (array_key_exists('source', $row)) {
			$this->source = $row['source'];
		}
		if (array_key_exists('remote_source_id', $row)) {
			$this->remote_source_id = $row['remote_source_id'];
		}
	}

	/*****
	** Create a new poi
	*****/
	public function insert() {
		global $user;
		global $config;
		
		// Création d'un nouveau POI.
		$con = sql_connect();

		pg_query($con, "BEGIN");

		$query = "INSERT INTO contents (is_commentable, is_public, permalink, creation_date, type, poi_type) VALUES
			($1, TRUE, $2, $3, $4, $5) RETURNING id";

		pg_prepare($con, "prepare1", $query) 
			or die ("Cannot prepare statement\n");
		$result = pg_execute($con, "prepare1", array($this->is_commentable, $this->permalink, date('r'), $this->type, $this->poi_type))
			or die ("Cannot execute statement\n");

		$this->content_id = pg_fetch_assoc($result)['id'];

		$query = "INSERT INTO content_locales (content_id, locale, author) VALUES
			($1, $2, $3) RETURNING id";

		pg_prepare($con, "prepare2", $query) 
			or die ("Cannot prepare statement\n");
		$result = pg_execute($con, "prepare2", array($this->content_id, $this->locale, $user->id))
			or die ("Cannot execute statement\n");

		$this->locale_id = pg_fetch_assoc($result)['id'];

		$query = "INSERT INTO content_versions (version, update_date, is_archive, name, content, locale_id) VALUES
			('0', $1, FALSE, $2, $3, $4) RETURNING id";

		pg_prepare($con, "prepare3", $query) 
			or die ("Cannot prepare statement\n");

		$result = pg_execute($con, "prepare3", array(date('r'), $this->name, $this->parameters, $this->locale_id))
			or die ("Cannot execute statement\n");

		$this->version_id = pg_fetch_assoc($result)['id'];

		$query = "INSERT INTO content_version_poi_specifications (content_version_id, geom, source_id, remote_source_id) VALUES
			($1, ST_SetSRID(ST_MakePoint($2, $3, $4), 4326), $5, $6)";

		pg_prepare($con, "prepare4", $query) 
			or die ("Cannot prepare statement\n");
		$result = pg_execute($con, "prepare4", array($this->version_id, $this->lon, $this->lat, $this->ele ,$this->source_id, $this->remote_source_id))
			or die ("Cannot execute statement\n");

		$query = "INSERT INTO content_contributors (content, contributor) VALUES
			($1, $2)";

		pg_prepare($con, "prepare5", $query) 
			or die ("Cannot prepare statement\n");
		$result = pg_execute($con, "prepare5", array($this->locale_id, $user->id))
			or die ("Cannot execute statement\n");

		pg_query($con, "COMMIT");

		pg_close($con);

		error_log(
			date('r')." \t".$user->name." (".$user->id.") \tINSERT \tCreate new poi '".$this->permalink."'\r\n",
			3,
			$config['logs_folder'].'poi.log');
	}

	/*****
	** Edit a POI by archiving the current version and inserting a new one
	*****/
	public function update(): void
	{
		global $user;
		global $config;

		if (
			!$this->content_id
			|| !$this->locale_id
			|| !$this->version_id
		) {
			throw new \RuntimeException(
				"Impossible de modifier un POI sans identifiants."
			);
		}

		if (!in_array($this->source_id, ['kab', 'wri'], true)) {
			throw new \RuntimeException(
				"Seule une version Kabano ou WRI peut être modifiée."
			);
		}

		$con = sql_connect();

		pg_query($con, "BEGIN");

		try {
			$currentResult = pg_query_params(
				$con,
				"SELECT content_versions.version
				 FROM content_versions
				 INNER JOIN content_version_poi_specifications specs
					 ON specs.content_version_id = content_versions.id
				 WHERE content_versions.id = $1
				   AND content_versions.locale_id = $2
				   AND content_versions.is_archive = FALSE
				   AND specs.source_id = $3
				 FOR UPDATE",
				[
					$this->version_id,
					$this->locale_id,
					$this->source_id
				]
			);

			if (
				$currentResult === false
				|| pg_num_rows($currentResult) !== 1
			) {
				throw new \RuntimeException(
					"Seule une version active de la source peut être modifiée."
				);
			}

			$archived = pg_query_params(
				$con,
				"UPDATE content_versions
				 SET is_archive = TRUE
				 WHERE id = $1
				   AND locale_id = $2
				   AND is_archive = FALSE",
				[$this->version_id, $this->locale_id]
			);

			if ($archived === false) {
				throw new \RuntimeException(pg_last_error($con));
			}

			$maxResult = pg_query_params(
				$con,
				"SELECT COALESCE(MAX(version), -1) AS max_version
				 FROM content_versions
				 WHERE locale_id = $1",
				[$this->locale_id]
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
					$this->name,
					$this->parameters,
					$this->locale_id
				]
			);

			if ($versionResult === false) {
				throw new \RuntimeException(pg_last_error($con));
			}

			$this->version_id = pg_fetch_assoc($versionResult)['id'];
			$this->version = $nextVersion;

			$specResult = pg_query_params(
				$con,
				"INSERT INTO content_version_poi_specifications
					(content_version_id, geom, source_id, remote_source_id)
				 VALUES (
					$1,
					ST_SetSRID(ST_MakePoint($2, $3, $4), 4326),
					$5,
					$6
				 )",
				[
					$this->version_id,
					$this->lon,
					$this->lat,
					$this->ele ?? 0,
					$this->source_id,
					$this->remote_source_id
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
					$this->is_commentable ? 't' : 'f',
					$this->poi_type,
					$this->content_id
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
				[$this->locale_id, $user->id]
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

		error_log(
			date('r')
			." \t".$user->name
			." (".$user->id.")"
			." \tUPDATE"
			." \tEdit POI '".$this->permalink."'\r\n",
			3,
			$config['logs_folder'].'poi.log'
		);
	}

	/*****
	** Archive a POI
	*****/
	public function delete() {
		global $user;
		global $config;

		// Archivage logique du POI.
		$con = sql_connect();

		$query = "UPDATE contents SET is_public = FALSE WHERE id = $1";

		pg_prepare($con, "poi_delete", $query);
		pg_execute($con, "poi_delete", array($this->content_id));

		pg_close($con);

		error_log(
			date('r')." \t".$user->name." (".$user->id.") \tDELETE \tArchive POI '".$this->permalink."'\r\n",
			3,
			$config['logs_folder'].'poi.log'
		);
	}

	/*****
	** Restore a POI
	*****/
	public function restore() {
		global $user;
		global $config;

		// Restauration d'un POI archivé.
		$con = sql_connect();

		$query = "UPDATE contents SET is_public = TRUE WHERE id = $1";

		pg_prepare($con, "poi_restore", $query);
		pg_execute($con, "poi_restore", array($this->content_id));

		pg_close($con);

		error_log(
			date('r')." \t".$user->name." (".$user->id.") \tRESTORE \tPublish POI '".$this->permalink."'\r\n",
			3,
			$config['logs_folder'].'poi.log'
		);
	}

	public function getSources(): void
	{
	    if (!$this->content_id) {
	        $this->sources = [];
	        return;
	    }

	    $con = sql_connect();

	    $query = "
	        SELECT DISTINCT ON (
	            specs.source_id,
	            COALESCE(specs.remote_source_id, '')
	        )
	            content_versions.id AS version_id,
	            specs.source_id,
	            specs.remote_source_id,
	            sources.display_name AS source_name,
	            sources.website AS source_website
	        FROM content_locales
	        INNER JOIN content_versions
	            ON content_versions.locale_id = content_locales.id
	        INNER JOIN content_version_poi_specifications specs
	            ON specs.content_version_id = content_versions.id
	        LEFT JOIN sources
	            ON sources.id = specs.source_id
	        WHERE content_locales.content_id = $1
	            AND content_versions.is_archive = FALSE
	            AND specs.source_id IS NOT NULL
	        ORDER BY
	            specs.source_id,
	            COALESCE(specs.remote_source_id, ''),
	            content_versions.update_date DESC,
	            content_versions.id DESC
	    ";

	    $result = pg_query_params($con, $query, [$this->content_id]);

	    if ($result === false) {
	        $error = pg_last_error($con);
	        pg_close($con);
	        throw new \RuntimeException($error);
	    }

	    $this->sources = pg_fetch_all($result) ?: [];
	    pg_close($con);
	}

	public function checkVersionById(
	    string $permalink,
	    int $versionId,
	    bool $includePrivate = false
	): bool {
	    $con = sql_connect();

	    $query = "SELECT
	        content_versions.id AS version_id,
	        content_versions.version,
	        content_versions.update_date,
	        content_versions.is_archive,
	        content_versions.name,
	        content_versions.content AS parameters,

	        contents.id AS content_id,
	        contents.permalink,
	        contents.creation_date,
	        contents.is_public,
	        contents.is_commentable,
	        contents.type,
	        contents.poi_type,

	        content_locales.id AS locale_id,
	        content_locales.locale,
	        content_locales.author,

	        specs.source_id,
	        specs.remote_source_id,
	        ST_X(specs.geom) AS lon,
	        ST_Y(specs.geom) AS lat,
	        ST_Z(specs.geom) AS ele,

	        sources.display_name AS source

	        FROM contents
	        INNER JOIN content_locales
	            ON contents.id = content_locales.content_id
	        INNER JOIN content_versions
	            ON content_locales.id = content_versions.locale_id
	        LEFT JOIN content_version_poi_specifications specs
	            ON specs.content_version_id = content_versions.id
	        LEFT JOIN sources
	            ON sources.id = specs.source_id

	        WHERE contents.permalink = $1
	          AND contents.type = 'poi'
	          AND content_versions.id = $2
	          AND content_versions.is_archive = FALSE";

	    if (!$includePrivate) {
	        $query .= " AND contents.is_public = TRUE";
	    }

	    $query .= " LIMIT 1";

	    $result = pg_query_params(
	        $con,
	        $query,
	        [$permalink, $versionId]
	    );

	    if ($result === false) {
	        $error = pg_last_error($con);
	        pg_close($con);
	        throw new \RuntimeException($error);
	    }

	    $row = pg_fetch_assoc($result);
	    pg_close($con);

	    if (!$row) {
	        return false;
	    }

	    $this->populate($row);
	    return true;
	}

	public function checkLatestSourceVersion(
	    string $permalink,
	    string $sourceId,
	    bool $includePrivate = false
	): bool {
	    $con = sql_connect();

	    $query = "SELECT
	        content_versions.id AS version_id,
	        content_versions.version,
	        content_versions.update_date,
	        content_versions.is_archive,
	        content_versions.name,
	        content_versions.content AS parameters,

	        contents.id AS content_id,
	        contents.permalink,
	        contents.creation_date,
	        contents.is_public,
	        contents.is_commentable,
	        contents.type,
	        contents.poi_type,

	        content_locales.id AS locale_id,
	        content_locales.locale,
	        content_locales.author,

	        specs.source_id,
	        specs.remote_source_id,
	        ST_X(specs.geom) AS lon,
	        ST_Y(specs.geom) AS lat,
	        ST_Z(specs.geom) AS ele,

	        sources.display_name AS source

	        FROM contents
	        INNER JOIN content_locales
	            ON contents.id = content_locales.content_id
	        INNER JOIN content_versions
	            ON content_locales.id = content_versions.locale_id
	        INNER JOIN content_version_poi_specifications specs
	            ON specs.content_version_id = content_versions.id
	        LEFT JOIN sources
	            ON sources.id = specs.source_id

	        WHERE contents.permalink = $1
	          AND contents.type = 'poi'
	          AND content_versions.is_archive = FALSE
	          AND specs.source_id = $2";

	    if (!$includePrivate) {
	        $query .= " AND contents.is_public = TRUE";
	    }

	    $query .= " ORDER BY content_versions.update_date DESC,
	                         content_versions.id DESC
	                LIMIT 1";

	    $result = pg_query_params(
	        $con,
	        $query,
	        [$permalink, $sourceId]
	    );

	    if ($result === false) {
	        $error = pg_last_error($con);
	        pg_close($con);
	        throw new \RuntimeException($error);
	    }

	    $row = pg_fetch_assoc($result);
	    pg_close($con);

	    if (!$row) {
	        return false;
	    }

	    $this->populate($row);
	    return true;
	}

	public function checkLatestSourceVersionByRemoteId(
		string $sourceId,
		string $remoteSourceId,
		bool $includePrivate = false
	): bool {
		$con = sql_connect();

		$query = "SELECT
			content_versions.id AS version_id,
			content_versions.version,
			content_versions.update_date,
			content_versions.is_archive,
			content_versions.name,
			content_versions.content AS parameters,

			contents.id AS content_id,
			contents.permalink,
			contents.creation_date,
			contents.is_public,
			contents.is_commentable,
			contents.type,
			contents.poi_type,

			content_locales.id AS locale_id,
			content_locales.locale,
			content_locales.author,

			specs.source_id,
			specs.remote_source_id,
			ST_X(specs.geom) AS lon,
			ST_Y(specs.geom) AS lat,
			ST_Z(specs.geom) AS ele,

			sources.display_name AS source

			FROM contents
			INNER JOIN content_locales
				ON contents.id = content_locales.content_id
			INNER JOIN content_versions
				ON content_locales.id = content_versions.locale_id
			INNER JOIN content_version_poi_specifications specs
				ON specs.content_version_id = content_versions.id
			LEFT JOIN sources
				ON sources.id = specs.source_id

			WHERE content_versions.is_archive = FALSE
			  AND specs.source_id = $1
			  AND specs.remote_source_id = $2";

		if (!$includePrivate) {
			$query .= " AND contents.is_public = TRUE";
		}

		$query .= " ORDER BY content_versions.update_date DESC,
		                         content_versions.id DESC
		        LIMIT 1";

		$result = pg_query_params(
			$con,
			$query,
			[$sourceId, $remoteSourceId]
		);

		if ($result === false) {
			$error = pg_last_error($con);
			pg_close($con);
			throw new \RuntimeException($error);
		}

		$row = pg_fetch_assoc($result);
		pg_close($con);

		if (!$row) {
			return false;
		}

		$this->populate($row);
		return true;
	}
}

// Liste de points d'intérêt (POI).
class Pois
{
	public $objs = [];
	public $number = 0;

	// Liste des POIs publiés (ou archivés si demandé).
	public function listPoisBBOX($n,$s,$e,$w,$archive=0) {

		// Chargement des POIs avec leurs versions actives.
		$con = sql_connect();

		$query = "SELECT
			content_versions.id AS version_id,
			content_versions.version,
			content_versions.update_date,
			content_versions.is_archive,
			content_versions.name,
			content_versions.content AS parameters,

			contents.id AS content_id,
			contents.permalink,
			contents.creation_date,
			contents.is_public,
			contents.is_commentable,
			contents.type,
			contents.poi_type,

			content_locales.id AS locale_id,
			content_locales.locale,
			content_locales.author,

			specs.source_id,
			specs.remote_source_id,
			ST_X(specs.geom) AS lon,
			ST_Y(specs.geom) AS lat,
			ST_Z(specs.geom) AS ele,

			sources.display_name AS source

			FROM contents
			INNER JOIN content_locales
				ON contents.id = content_locales.content_id
			INNER JOIN content_versions
				ON content_locales.id = content_versions.locale_id
			LEFT JOIN content_version_poi_specifications specs
				ON specs.content_version_id = content_versions.id
			LEFT JOIN sources
				ON sources.id = specs.source_id

			WHERE contents.type = 'poi'
				AND content_versions.is_archive = FALSE
				AND specs.geom && ST_MakeEnvelope(
					$1,
					$2,
					$3,
					$4,
					4326
				)
				";

		if ($archive != 1)
			$query .= " AND contents.is_public=TRUE ";

		$query .= " ORDER BY content_versions.update_date DESC";

		pg_prepare($con, "pois_bbox", $query);
		$result = pg_execute($con, "pois_bbox", [$w, $s, $e, $n]);

		pg_close($con);

		for ($i = 0; $i < pg_num_rows($result); $i++) {
			$row = pg_fetch_assoc($result, $i);
			$this->objs[$i] = new Poi;
			$this->objs[$i]->populate($row);
		}
	}

	public function getVectorTile($z, $x, $y)
	{
		$con = sql_connect();
		pg_query($con, "SET jit=off");

		$grid = pow(2, 9 - $z) * 2000;

		$sql = "WITH tile AS ( SELECT
					ST_TileEnvelope($1, $2, $3) AS tile_geom
				),

			mvtgeom AS (
			    SELECT DISTINCT ON (
			            FLOOR(ST_X(ST_Transform(specs.geom, 3857)) / $4),
			            FLOOR(ST_Y(ST_Transform(specs.geom, 3857)) / $4)
			        )
			        CAST(contents.id AS integer) AS id,
			        contents.poi_type::text AS poi_type,
			        contents.permalink::text AS permalink,
			        ST_AsMVTGeom(
			            ST_Transform(specs.geom, 3857),
			            tile.tile_geom,
			            4096,
			            64,
			            true
			        ) AS geom
			    FROM content_version_poi_specifications specs
			    INNER JOIN content_versions
			        ON specs.content_version_id = content_versions.id
			    INNER JOIN content_locales
			        ON content_versions.locale_id = content_locales.id
			    INNER JOIN contents
			        ON content_locales.content_id = contents.id
			    CROSS JOIN tile
			    WHERE contents.type = 'poi'
			        AND specs.geom IS NOT NULL
			        AND ST_Transform(specs.geom, 3857) && tile.tile_geom
			    ORDER BY
			        FLOOR(ST_X(ST_Transform(specs.geom, 3857)) / $4),
			        FLOOR(ST_Y(ST_Transform(specs.geom, 3857)) / $4),
			        contents.id
			)
			SELECT ST_AsMVT( mvtgeom, 'pois', 4096, 'geom' )
			FROM mvtgeom
			WHERE geom IS NOT NULL";

		$result = pg_query_params(
			$con,
			$sql,
			[$z, $x, $y, $grid]
		);

		if (!$result) {
			throw new \Exception(
				pg_last_error($con)
			);
		}

		$row = pg_fetch_row($result);

		pg_close($con);

		return pg_unescape_bytea($row[0]);
	}

	public function getHistory($permalink, ?string $sourceId = null): void
	{
		$con = sql_connect();

		$query = "
			WITH history AS (
				SELECT
					content_versions.id AS version_id,
					content_versions.version,
					content_versions.update_date,
					content_versions.is_archive,
					content_versions.name,
					content_versions.content AS parameters,

					contents.id AS content_id,
					contents.permalink,
					contents.creation_date,
					contents.is_public,
					contents.is_commentable,
					contents.type,
					contents.poi_type,

					content_locales.id AS locale_id,
					content_locales.locale,
					content_locales.author,

					specs.source_id,
					specs.remote_source_id,
					ST_X(specs.geom) AS lon,
					ST_Y(specs.geom) AS lat,
					ST_Z(specs.geom) AS ele,

					sources.display_name AS source,

					ROW_NUMBER() OVER (
						ORDER BY content_versions.update_date DESC,
							content_versions.id DESC
					) - 1 AS history_index

				FROM contents
				INNER JOIN content_locales
					ON contents.id = content_locales.content_id
				INNER JOIN content_versions
					ON content_locales.id = content_versions.locale_id
				LEFT JOIN content_version_poi_specifications specs
					ON specs.content_version_id = content_versions.id
				LEFT JOIN sources
					ON sources.id = specs.source_id

				WHERE contents.permalink = $1
					AND contents.type = 'poi'
			)
			SELECT *
			FROM history
			WHERE source_id = $2
			ORDER BY update_date DESC, version_id DESC
		";

		$result = pg_query_params($con, $query, [$permalink, $sourceId]);

		if ($result === false) {
			$error = pg_last_error($con);
			pg_close($con);
			throw new \RuntimeException($error);
		}

		$this->number = pg_num_rows($result);

		for ($i = 0; $i < $this->number; $i++) {
			$row = pg_fetch_assoc($result, $i);
			$this->objs[$i] = new Poi;
			$this->objs[$i]->populate($row);
			$this->objs[$i]->history_index = $row['history_index'];
		}

		pg_close($con);
	}
}
