<?php

namespace Kabano\Import;

use RuntimeException;

require_once($config['includes_folder']."database.php");

class WriCommentImporter
{
	private $con;

	public function __construct()
	{
		$this->con = \Kabano\sql_connect();
	}

	public function countPoints(): int
	{
		$result = pg_query(
			$this->con,
			"SELECT COUNT(DISTINCT specs.remote_source_id) AS total
			 FROM content_version_poi_specifications specs
			 INNER JOIN content_versions versions
			 	ON versions.id = specs.content_version_id
			 INNER JOIN content_locales locales
			 	ON locales.id = versions.locale_id
			 INNER JOIN contents
			 	ON contents.id = locales.content_id
			 WHERE contents.type = 'poi'
			 	AND specs.source_id = 'wri'
			 	AND specs.remote_source_id IS NOT NULL
			 	AND versions.is_archive = FALSE"
		);

		if ($result === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		return (int)pg_fetch_assoc($result)['total'];
	}

	public function importBatch(
		string $mode,
		int $offset,
		int $batchSize = 50
	): array {
		if (!in_array($mode, ['comments', 'photos'], true)) {
			throw new \InvalidArgumentException("Mode d’import WRI invalide.");
		}

		if ($offset < 0 || $batchSize < 1 || $batchSize > 200) {
			throw new \InvalidArgumentException("Lot d’import WRI invalide.");
		}

		$total = $this->countPoints();

		$pointsResult = pg_query_params(
			$this->con,
			"SELECT DISTINCT ON (specs.remote_source_id)
				specs.remote_source_id,
				locales.content_id
			 FROM content_version_poi_specifications specs
			 INNER JOIN content_versions versions
			 	ON versions.id = specs.content_version_id
			 INNER JOIN content_locales locales
			 	ON locales.id = versions.locale_id
			 INNER JOIN contents
			 	ON contents.id = locales.content_id
			 WHERE contents.type = 'poi'
			 	AND specs.source_id = 'wri'
			 	AND specs.remote_source_id IS NOT NULL
			 	AND versions.is_archive = FALSE
			 ORDER BY
			 	specs.remote_source_id,
			 	versions.update_date DESC,
			 	versions.id DESC
			 LIMIT $1 OFFSET $2",
			[$batchSize, $offset]
		);

		if ($pointsResult === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		$points = pg_fetch_all($pointsResult) ?: [];

		if ($points === []) {
			return [
				'processed' => min($offset, $total),
				'total' => $total,
				'created' => 0,
				'updated' => 0,
				'photos' => 0,
				'done' => true
			];
		}

		$contentByPoint = [];
		$pointIds = [];

		foreach ($points as $point) {
			$remotePointId = (string)$point['remote_source_id'];

			$contentByPoint[$remotePointId] = (int)$point['content_id'];
			$pointIds[] = $remotePointId;
		}

		$comments = $this->fetchComments($pointIds);
		$created = 0;
		$updated = 0;
		$photos = 0;

		foreach ($comments as $comment) {
			$remoteId = (string)($comment['id_commentaire'] ?? '');
			$pointId = (string)($comment['id_point'] ?? '');
			$text = trim((string)($comment['texte_commentaire'] ?? ''));

			$originalPhotoUrl = trim(
				(string)($comment['photo-originale'] ?? '')
			);
			$reducedPhotoUrl = trim(
				(string)($comment['photo-reduite'] ?? '')
			);
			$thumbnailPhotoUrl = trim(
				(string)($comment['photo-vignette'] ?? '')
			);

			$externalAuthor = trim(
				(string)($comment['auteur_commentaire'] ?? '')
			);
			$commentDate = (string)(
				$comment['date_commentaire'] ?? ''
			);

			if ($externalAuthor === '') {
				$externalAuthor = 'Contributeur anonyme';
			}

			$externalAuthor .= ' sur refuges.info';

			if (
				!preg_match('/^\d+$/', $remoteId)
				|| !isset($contentByPoint[$pointId])
				|| (
					$text === ''
					&& $originalPhotoUrl === ''
					&& $reducedPhotoUrl === ''
				)
			) {
				continue;
			}

			if ($mode === 'comments') {
				$result = $this->importComment(
					$remoteId,
					$contentByPoint[$pointId],
					$text,
					$originalPhotoUrl,
					$reducedPhotoUrl,
					$thumbnailPhotoUrl,
					$externalAuthor,
					$commentDate
				);

				$created += $result['created'];
				$updated += $result['updated'];
				continue;
			}

			if ($this->importPhoto($remoteId, $originalPhotoUrl)) {
				$photos++;
			}
		}

		$processed = min($offset + count($points), $total);

		return [
			'processed' => $processed,
			'total' => $total,
			'created' => $created,
			'updated' => $updated,
			'photos' => $photos,
			'done' => $processed >= $total
		];
	}

	private function fetchComments(array $pointIds): array
	{
		if ($pointIds === []) {
			return [];
		}

		$url = 'https://www.refuges.info/api/commentaires?'
			.http_build_query([
				'id_point' => implode(',', $pointIds),
				'format' => 'json',
				'format_texte' => 'texte'
			]);

		$handle = curl_init($url);

		if ($handle === false) {
			throw new RuntimeException(
				"Impossible d’initialiser la requête vers refuges.info."
			);
		}

		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 45,
			CURLOPT_USERAGENT => 'KabanoBot/1.0 (+https://kabano.org)'
		]);

		$response = curl_exec($handle);
		$status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
		$error = curl_error($handle);

		if ($response === false || $status < 200 || $status >= 300) {
			throw new RuntimeException(
				"Échec de récupération des commentaires WRI : "
				.($error !== '' ? $error : 'HTTP '.$status)
			);
		}

		$data = json_decode($response, true);

		if (!is_array($data)) {
			throw new RuntimeException(
				"Réponse JSON invalide de l’API commentaires WRI."
			);
		}

		unset($data['copyright']);

		return array_values(
			array_filter($data, 'is_array')
		);
	}

	private function importComment(
		string $remoteId,
		int $contentId,
		string $text,
		string $originalPhotoUrl,
		string $reducedPhotoUrl,
		string $thumbnailPhotoUrl,
		string $externalAuthor,
		string $date
	): array {
		global $user;

		$markerPrefix = '<!-- WRI:'.$remoteId.':';
		$findResult = pg_query_params(
			$this->con,
			"SELECT id, comment, creation_date
			 FROM content_comments
			 WHERE content = $1
			 	AND POSITION($2 IN comment) > 0
			 ORDER BY id
			 LIMIT 1",
			[$contentId, $markerPrefix]
		);

		if ($findResult === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		$existing = pg_fetch_assoc($findResult);

		$photoHash = $originalPhotoUrl !== ''
			? hash('sha256', $originalPhotoUrl)
			: '-';

		$commentDate = $this->parseDate($date);
		$externalPhotoUrl = $this->normalizeExternalPhotoUrl(
			$reducedPhotoUrl
		);
		$externalPhotoThumbnailUrl =
			$this->normalizeExternalPhotoUrl($thumbnailPhotoUrl);

		if ($externalPhotoUrl === null) {
			$externalPhotoUrl = $this->normalizeExternalPhotoUrl(
				$originalPhotoUrl
			);
		}

		$externalAuthor = $externalAuthor !== ''
			? $externalAuthor
			: null;

		if ($existing === false) {
			if (!isset($user->id)) {
				throw new RuntimeException(
					"Impossible d’identifier l’auteur de l’import WRI."
				);
			}

			$storedText = $this->withMarker(
				$text,
				$remoteId,
				$photoHash
			);

			$insertResult = pg_query_params(
				$this->con,
				"INSERT INTO content_comments
					(version, creation_date, update_date, author,
					 external_author, external_photo_url,
					 external_photo_thumbnail_url, is_public,
					 is_archive, content, comment, locale)
				 VALUES (0, $1, $1, $2, $3, $4, $5, TRUE,
				 	FALSE, $6, $7, 'fr_FR')
				 RETURNING id",
				[
					$commentDate,
					$user->id,
					$externalAuthor,
					$externalPhotoUrl,
					$externalPhotoThumbnailUrl,
					$contentId,
					$storedText
				]
			);

			if ($insertResult === false) {
				throw new RuntimeException(pg_last_error($this->con));
			}

			return ['created' => 1, 'updated' => 0];
		}

		$oldText = $this->visibleText((string)$existing['comment']);
		$textChanged = $oldText !== $text;
		$storedText = $this->withMarker(
			$text,
			$remoteId,
			$photoHash
		);

		if ($textChanged) {
			$updateResult = pg_query_params(
				$this->con,
				"UPDATE content_comments
				 SET comment = $1,
				 	external_author = $2,
				 	external_photo_url = $3,
				 	external_photo_thumbnail_url = $4,
				 	creation_date = $5,
				 	update_date = $5,
				 	version = version + 1
				 WHERE id = $6",
				[
					$storedText,
					$externalAuthor,
					$externalPhotoUrl,
					$externalPhotoThumbnailUrl,
					$commentDate,
					$existing['id']
				]
			);
		} else {
			// Actualise les métadonnées sans créer de nouvelle version.
			$updateResult = pg_query_params(
				$this->con,
				"UPDATE content_comments
				 SET comment = $1,
				 	external_author = $2,
				 	external_photo_url = $3,
				 	external_photo_thumbnail_url = $4,
				 	creation_date = $5
				 WHERE id = $6",
				[
					$storedText,
					$externalAuthor,
					$externalPhotoUrl,
					$externalPhotoThumbnailUrl,
					$commentDate,
					$existing['id']
				]
			);
		}

		if ($updateResult === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		return [
			'created' => 0,
			'updated' => $textChanged ? 1 : 0
		];
	}

	private function importPhoto(
		string $remoteId,
		string $photoUrl
	): bool {
		global $config;

		if ($photoUrl === '') {
			return false;
		}

		$markerPrefix = '<!-- WRI:'.$remoteId.':';
		$commentResult = pg_query_params(
			$this->con,
			"SELECT id, comment
			 FROM content_comments
			 WHERE POSITION($1 IN comment) > 0
			 LIMIT 1",
			[$markerPrefix]
		);

		if ($commentResult === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		$comment = pg_fetch_assoc($commentResult);

		if ($comment === false) {
			return false;
		}

		$photoUrl = trim($photoUrl);

		// L’API WRI renvoie généralement un chemin du type
		// /photos_points/123-originale.jpeg, sans nom d’hôte.
		if (
			str_starts_with($photoUrl, '/')
			&& !str_starts_with($photoUrl, '//')
		) {
			$photoPath = parse_url($photoUrl, PHP_URL_PATH);

			if (
				!is_string($photoPath)
				|| !str_starts_with($photoPath, '/photos_points/')
			) {
				throw new RuntimeException(
					"Chemin de photo WRI refusé."
				);
			}

			$photoUrl = 'https://www.refuges.info'.$photoUrl;
		}

		$parts = parse_url($photoUrl);

		if ($parts === false) {
			throw new RuntimeException(
				"URL de photo WRI invalide."
			);
		}

		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)($parts['host'] ?? ''));
		$path = (string)($parts['path'] ?? '');

		if (
			!in_array($scheme, ['http', 'https'], true)
			|| !in_array($host, ['refuges.info', 'www.refuges.info'], true)
			|| !str_starts_with($path, '/photos_points/')
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['port'])
		) {
			throw new RuntimeException(
				"URL de photo WRI refusée."
			);
		}

		$sourceHash = hash('sha256', $photoUrl);
		$markerPattern =
			'/<!-- WRI:'.preg_quote($remoteId, '/')
			.':([a-f0-9]{64}|-) -->$/';

		if (
			preg_match(
				$markerPattern,
				(string)$comment['comment'],
				$markerMatches
			) !== 1
		) {
			throw new RuntimeException(
				"Marqueur du commentaire WRI invalide."
			);
		}

		$storedHash = $markerMatches[1];
		$folder = rtrim(
			$config['medias_folder'],
			'/'
		).'/comment_photos/';

		$photoResult = pg_query_params(
			$this->con,
			"SELECT id, url
			 FROM content_comment_photos
			 WHERE comment_id = $1
			 ORDER BY id
			 LIMIT 1",
			[$comment['id']]
		);

		if ($photoResult === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		$existingPhoto = pg_fetch_assoc($photoResult);

		if (
			$storedHash === $sourceHash
			&& $existingPhoto !== false
			&& is_file($folder.basename($existingPhoto['url']))
		) {
			return false;
		}

		$handle = curl_init($photoUrl);

		if ($handle === false) {
			throw new RuntimeException(
				"Impossible d’initialiser le téléchargement de la photo."
			);
		}

		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_USERAGENT => 'KabanoBot/1.0 (+https://kabano.org)'
		]);

		$image = curl_exec($handle);
		$status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
		$mime = (string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
		$error = curl_error($handle);

		if (
			$image === false
			|| $status < 200
			|| $status >= 300
			|| !str_starts_with($mime, 'image/')
		) {
			throw new RuntimeException(
				"Échec du téléchargement d’une photo WRI : "
				.($error !== '' ? $error : 'réponse image invalide')
			);
		}

		$imageInfo = getimagesizefromstring($image);

		if ($imageInfo === false) {
			throw new RuntimeException("Fichier photo WRI invalide.");
		}

		$extension = match ($imageInfo['mime']) {
			'image/jpeg' => 'jpg',
			'image/png' => 'png',
			'image/webp' => 'webp',
			default => throw new RuntimeException(
				"Format de photo WRI non supporté."
			)
		};

		if (!is_dir($folder) && !mkdir($folder, 0775, true)) {
			throw new RuntimeException(
				"Impossible de créer le dossier des photos de commentaires."
			);
		}

		$filename = 'wri_'
			.hash('sha256', $remoteId)
			.'.'.$extension;
		$destination = $folder.$filename;

		if (file_put_contents($destination, $image, LOCK_EX) === false) {
			throw new RuntimeException(
				"Impossible d’enregistrer une photo WRI."
			);
		}

		if ($existingPhoto === false) {
			$savePhoto = pg_query_params(
				$this->con,
				"INSERT INTO content_comment_photos (comment_id, url)
				 VALUES ($1, $2)",
				[$comment['id'], $filename]
			);
		} else {
			$savePhoto = pg_query_params(
				$this->con,
				"UPDATE content_comment_photos
				 SET url = $1
				 WHERE id = $2",
				[$filename, $existingPhoto['id']]
			);

			$oldFilename = basename((string)$existingPhoto['url']);

			if (
				$oldFilename !== $filename
				&& is_file($folder.$oldFilename)
			) {
				unlink($folder.$oldFilename);
			}
		}

		if ($savePhoto === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		$updatedText = preg_replace(
			$markerPattern,
			'<!-- WRI:'.$remoteId.':'.$sourceHash.' -->',
			(string)$comment['comment']
		);

		if (!is_string($updatedText)) {
			throw new RuntimeException(
				"Impossible de mettre à jour le marqueur de photo WRI."
			);
		}

		$markerUpdate = pg_query_params(
			$this->con,
			"UPDATE content_comments
			 SET comment = $1
			 WHERE id = $2",
			[$updatedText, $comment['id']]
		);

		if ($markerUpdate === false) {
			throw new RuntimeException(pg_last_error($this->con));
		}

		return true;
	}

	private function normalizeExternalPhotoUrl(
		string $photoUrl
	): ?string {
		$photoUrl = trim($photoUrl);

		if ($photoUrl === '') {
			return null;
		}

		$parts = parse_url($photoUrl);

		if ($parts === false) {
			return null;
		}

		$path = (string)($parts['path'] ?? '');

		if (
			!isset($parts['host'])
			&& str_starts_with($path, '/photos_points/')
		) {
			$host = 'www.refuges.info';
		} else {
			$scheme = strtolower((string)($parts['scheme'] ?? ''));
			$host = strtolower((string)($parts['host'] ?? ''));

			if (
				!in_array($scheme, ['http', 'https'], true)
				|| !in_array(
					$host,
					['refuges.info', 'www.refuges.info'],
					true
				)
				|| isset($parts['user'])
				|| isset($parts['pass'])
				|| isset($parts['port'])
			) {
				return null;
			}
		}

		if (
			!str_starts_with($path, '/photos_points/')
			|| str_contains($path, '..')
		) {
			return null;
		}

		$url = 'https://'.$host.$path;

		if (isset($parts['query']) && $parts['query'] !== '') {
			$url .= '?'.$parts['query'];
		}

		return $url;
	}

	private function withMarker(
		string $text,
		string $remoteId,
		string $photoHash
	): string {
		$text = preg_replace(
			'/\s*<!-- WRI:\d+:(?:[a-f0-9]{64}|-) -->$/',
			'',
			$text
		);

		return rtrim((string)$text)
			."\n<!-- WRI:"
			.$remoteId
			.':'
			.$photoHash
			.' -->';
	}

	private function visibleText(string $text): string
	{
		$text = preg_replace(
			'/\s*<!-- WRI:\d+:(?:[a-f0-9]{64}|-) -->$/',
			'',
			$text
		);

		return rtrim((string)$text);
	}

	private function parseDate($date): string
	{
		if (!is_string($date) || trim($date) === '') {
			return date('Y-m-d H:i:s');
		}

		$timestamp = strtotime($date);

		if ($timestamp === false) {
			return date('Y-m-d H:i:s');
		}

		return date('Y-m-d H:i:s', $timestamp);
	}
}