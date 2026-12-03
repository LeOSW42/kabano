<?php

require_once($config['includes_folder']."database.php");

/**
 * Contrôleur des pages d'administration (logs, sauvegardes, stats).
 */

if(isset($controller->splitted_url[1]) && $user->rankIsHigher("moderator")) {
	switch ($controller->splitted_url[1]) {
		case '': case 'admin':
			$head['title'] = "Administration";
			include ($config['views_folder']."d.admin.html");
			break;
		case 'git-pull':
			// Mise à jour du dépôt depuis l'interface d'administration.
			if ($user->rankIsHigher("administrator")) {
				$head['title'] = "Mise à jour";

				$output = array();
				chdir($config['abs_root_folder']);
				exec("git pull 2>&1", $output);

				include ($config['views_folder']."d.admin.git-pull.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'logs':
			if ($user->rankIsHigher("moderator")) {
			$head['title'] = "Logs";

			$output = array();
			$files_list = scandir($config['logs_folder']);
			$logs_folder = realpath($config['logs_folder']);
			$logs_folder_root = $logs_folder !== false ? rtrim($logs_folder, DIRECTORY_SEPARATOR) : null;

				// Sélection du fichier de log à afficher.
				if (isset($controller->splitted_url[2]) && is_numeric($controller->splitted_url[2]) && intval($controller->splitted_url[2]) < count($files_list)-2) {
					$filenb = $controller->splitted_url[2];
				}
				else {
					$filenb = 0;
				}

			$log_file = $files_list[$filenb+2] ?? null;
			if ($logs_folder_root && $log_file) {
				$log_file = basename($log_file);
				$log_path = $logs_folder_root . DIRECTORY_SEPARATOR . $log_file;
				$real_log_path = realpath($log_path);
				if ($real_log_path && str_starts_with($real_log_path, $logs_folder_root . DIRECTORY_SEPARATOR)) {
					exec("tail -n 200 ".escapeshellarg($real_log_path)." | tac", $output);
				}
			}

				include ($config['views_folder']."d.admin.logs.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'wiki-files':
			if ($user->rankIsHigher("moderator")) {
				$head['css'] = "d.index.css;d.admin.css";
				$head['title'] = "Fichiers attachés au wiki";
				$rows_per_pages = 50;
			$files_folder = $config['medias_folder']."wiki/";
			$files_folder_real = realpath($files_folder);
			$files_folder_root = $files_folder_real !== false ? rtrim($files_folder_real, DIRECTORY_SEPARATOR) : rtrim($files_folder, DIRECTORY_SEPARATOR);

					// Delete a file
				if ($user->rankIsHigher("administrator")) {
				if(isset($controller->splitted_url[2]) && $controller->splitted_url[2]=='delete' && isset($controller->splitted_url[3])) {
					$safe_name = basename($controller->splitted_url[3]);
					$filename = $files_folder_root . DIRECTORY_SEPARATOR . $safe_name;
					$real_filename = realpath($filename);
					if ($real_filename && str_starts_with($real_filename, $files_folder_root . DIRECTORY_SEPARATOR)) {
						if (file_exists($real_filename)) {
							unlink($real_filename);
						}
						error_log(date('r')." \t".$user->name." (".$user->id.") \tDELETE \tDelete wiki file '".$safe_name."'\r\n",3,$config['logs_folder'].'wiki-files.log');
					}
				}
				}

					// Add a file
				if(isset($controller->splitted_url[2]) && $controller->splitted_url[2]=='upload' && isset($_FILES['file'])) {
					$safe_name = basename($_FILES['file']['name']);
					$filename = $files_folder_root . DIRECTORY_SEPARATOR . $safe_name;
					if($safe_name !== '' && move_uploaded_file($_FILES['file']['tmp_name'], $filename)) {
						error_log(date('r')." \t".$user->name." (".$user->id.") \tUPLOAD Upload wiki file '".$safe_name."'\r\n",3,$config['logs_folder'].'wiki-files.log');
					}

				}

					// Get the file list
			$files_list = scandir($files_folder_root);
					// Populate table
				foreach ($files_list as $file) {
					$file_path = $files_folder_root . DIRECTORY_SEPARATOR . $file;

					if (is_file($file_path)) {
						$file_info = [
							'name' => $file,
							'type' => mime_content_type($file_path),
							'creation_date' => date("Y-m-d H:i:s", filectime($file_path)),
							'size' => filesize($file_path),
						];

						$files[] = $file_info;
					}
				}
				$filenb = count($files);

					// Manage sorting
				if(isset($_GET['orderby']))
					$orderby = $_GET['orderby'];
				else
					$orderby = 'name';
				if(isset($_GET['order']) && $_GET['order']=='ASC') {
					$order = 'ASC';
					usort($files, function ($a, $b) use ($orderby) { return $a[$orderby] <=> $b[$orderby]; });
				}
				else {
					$order = 'DESC';
					usort($files, function ($a, $b) use ($orderby) { return $b[$orderby] <=> $a[$orderby]; });
				}

					// Get the correct page number
				if (!isset($controller->splitted_url[2]) OR $controller->splitted_url[2]=="" OR $controller->splitted_url[2]=="0" OR !is_numeric($controller->splitted_url[2])) {
					$page = 0;
				} else {
					$page = $controller->splitted_url[2] - 1;
				}
					// In case the wanted page is too big
				if($rows_per_pages * $page >= $filenb)
					$page = 0;

				$first = $page*$rows_per_pages+1;
				$last = (($page+1)*$rows_per_pages > $filenb ? $filenb : ($page+1)*$rows_per_pages);
				include ($config['views_folder']."d.admin.wiki-files.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'purge-tile-cache':
			if ($user->rankIsHigher("administrator")) {
				$cacheRoot = $config['public_folder']."cache/tiles";

				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator($cacheRoot, FilesystemIterator::SKIP_DOTS),
					RecursiveIteratorIterator::CHILD_FIRST
				);

				foreach ($iterator as $item) {
					if ($item->isDir()) {
						rmdir($item->getPathname());
					} else {
						unlink($item->getPathname());
					}
				}

				header("Location: ".$config['rel_root_folder']."admin");
				exit;
			} else {
				$notfound = 1;
			}
			break;
		case 'stats':
			if ($user->rankIsHigher("moderator")) {
				$head['title'] = "Statistiques";

				// Génération du rapport statistiques (GoAccess).
				$report = $config['public_folder'].'tmp/report.html';

				$files = glob('/var/log/nginx/kabano.org-access.log*.gz');

				$parts = [];

				if (!empty($files)) {
				    $parts[] = 'zcat ' . implode(' ', array_map('escapeshellarg', $files));
				}

				if (file_exists('/var/log/nginx/kabano.org-access.log.1')) {
				    $parts[] = 'cat /var/log/nginx/kabano.org-access.log.1';
				}

				$parts[] = 'cat /var/log/nginx/kabano.org-access.log';

				$command = '/bin/bash -c \'(' . implode(' && ', $parts) . ')'
				         . ' | goaccess --log-format=COMBINED --no-progress -o '
				         . escapeshellarg($report)
				         . ' -\' 2>&1';

				$output = shell_exec($command);

				include ($config['views_folder']."d.admin.stats.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'sql-backup':
			if ($user->rankIsHigher("administrator")) {
				$head['title'] = "Export SQL";

			// Suppression d'une sauvegarde existante.
			if(isset($controller->splitted_url[2]) && $controller->splitted_url[2]=='delete' && isset($controller->splitted_url[3])) {
				$tmp_folder = realpath($config['public_folder'].'tmp');
				if ($tmp_folder !== false) {
					$safe_name = basename($controller->splitted_url[3]);
					$tmp_folder_root = rtrim($tmp_folder, DIRECTORY_SEPARATOR);
					$delete_path = $tmp_folder_root . DIRECTORY_SEPARATOR . $safe_name;
					$real_delete_path = realpath($delete_path);
					if ($real_delete_path && str_starts_with($real_delete_path, $tmp_folder_root . DIRECTORY_SEPARATOR)) {
						if (file_exists($real_delete_path)) {
							unlink($real_delete_path);
						}
					}
				}
				$output = Array();
				$backup_file = Array();
			}
				else {
					// Génération d'une sauvegarde SQL.
					// Nom du fichier de sauvegarde
					$timestamp = date('Ymd_His');
					$backup_filename[0] = $timestamp.'_backup.sql';
					$backup_file[0] = $config['public_folder'].'tmp/'.$backup_filename[0];

					// Construction de la commande pg_dump
					$cmd = 'PGPASSWORD="'.$config['SQL_pass'].'" pg_dump -h '.$config['SQL_host'].' -U '.$config['SQL_user'].' -F c -b -v -f "'.$backup_file[0].'" '.$config['SQL_db'].' 2>&1';

					$output = [];
					$return_var = 0;
					exec($cmd, $output, $return_var);
				}

				$backup_files = glob($config['public_folder'].'tmp/*.sql');

				include ($config['views_folder']."d.admin.backup.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'files-backup':
			if ($user->rankIsHigher("administrator")) {
				$head['title'] = "Export des fichiers";
				$output = Array();
				$backup_file = Array();

				// Suppression d'une archive existante.
				if(isset($controller->splitted_url[2]) && $controller->splitted_url[2]=='delete' && isset($controller->splitted_url[3])) {
					$tmp_folder = realpath($config['public_folder'].'tmp');
					if ($tmp_folder !== false) {
						$safe_name = basename($controller->splitted_url[3]);
						$tmp_folder_root = rtrim($tmp_folder, DIRECTORY_SEPARATOR);
						$delete_path = $tmp_folder_root . DIRECTORY_SEPARATOR . $safe_name;
						$real_delete_path = realpath($delete_path);
						if ($real_delete_path && str_starts_with($real_delete_path, $tmp_folder_root . DIRECTORY_SEPARATOR)) {
							if (file_exists($real_delete_path)) {
								unlink($real_delete_path);
							}
						}
					}
				}
				else {
					// Création des archives de fichiers.
					// Nom du fichier de sauvegarde
					$timestamp = date('Ymd_His');
					$backup_source[0] = $config['public_folder'].'medias/avatars';
					$backup_source[1] = $config['public_folder'].'medias/wiki';
					$backup_source[2] = $config['public_folder'].'medias/comment_photos';
					$backup_filename[0] = $timestamp.'_avatar_files.zip';
					$backup_filename[1] = $timestamp.'_wiki_files.zip';
					$backup_filename[2] = $timestamp.'_comment_photos.zip';

					for($i=0;$i<3;$i++) {
						$backup_file[$i] = $config['public_folder'].'tmp/'.$backup_filename[$i];

						$backup[$i] = new ZipArchive();
						if ($backup[$i]->open($backup_file[$i], ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
						    $files = new RecursiveIteratorIterator(
						        new RecursiveDirectoryIterator($backup_source[$i]),
						        RecursiveIteratorIterator::LEAVES_ONLY
						    );

						    foreach ($files as $name => $file) {
						        if (!$file->isDir()) {
						            $filePath = $file->getRealPath();
						            $relativePath = substr($filePath, strlen(realpath($backup_source[$i])) + 1);
						            $backup[$i]->addFile($filePath, $relativePath);
						        }
						    }

						    $backup[$i]->close();
						} else {
							$output[0] = "Erreur lors de la création de l'archive $backup_filename[$i] avec les avatars de $backup_source[$i]";
						}
					}
				}

				$backup_files = glob($config['public_folder'].'tmp/*.zip');

				include ($config['views_folder']."d.admin.backup.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'orphan-photos':
			if ($user->rankIsHigher("administrator")) {
				$head['title'] = "Suppressions des photos orphelines";

				$folder = $config['medias_folder'] . 'comment_photos/';
			    $con = Kabano\sql_connect();

				// Suppression fichier orphelin
				if (isset($_GET['delete_file'])) {
				    $file = basename($_GET['delete_file']);
				    $path = $folder . $file;

				    if (file_exists($path)) {
				        unlink($path);
				    }
				}
				// Suppression entrée SQL orpheline
				if (isset($_GET['delete_db'])) {
				    $file = $_GET['delete_db'];

				    pg_prepare($con, "delete_orphan", "DELETE FROM content_comment_photos WHERE url = $1");
				    pg_execute($con, "delete_orphan", [$file]);
				}

				$files = array_diff(scandir($folder), ['.', '..']);

			    $sql = "SELECT id, url FROM content_comment_photos";
				$result = pg_query($con, $sql);
				$dbEntries = pg_fetch_all($result) ?: [];
				$dbFiles = array_column($dbEntries, 'url');

				$orphans_files = array_diff($files, $dbFiles);
				$orphans_db = array_diff($dbFiles, $files);
		
		        pg_close($con);

				include ($config['views_folder']."d.admin.orphans.html");
			}
			else {
				$notfound = 1;
			}
			break;
		case 'wri-import':
			if ($user->rankIsHigher("moderator")) {
				ini_set('memory_limit', '512M');
				require_once(
					$config['abs_root_folder']."src/Import/wri.php"
				);

				$head['title'] = "Import Refuges.info";

				if (in_array($_GET['action'] ?? '', ['comments-start', 'comments-batch'], true)) {
					require_once(
						$config['abs_root_folder']."src/Import/wri-comments.php"
					);

					header('Content-Type: application/json; charset=utf-8');
					header('Cache-Control: no-store');

					try {
						$importer = new \Kabano\Import\WriCommentImporter();

						if ($_GET['action'] === 'comments-start') {
							echo json_encode([
								'state' => 'ready',
								'total' => $importer->countPoints(),
								'processed' => 0
							], JSON_UNESCAPED_UNICODE);

							exit;
						}

						$mode = (string)($_GET['mode'] ?? '');
						$offset = filter_var(
							$_GET['offset'] ?? 0,
							FILTER_VALIDATE_INT
						);

						if ($offset === false || $offset < 0) {
							throw new \InvalidArgumentException(
								"Position du lot WRI invalide."
							);
						}

						$result = $importer->importBatch(
							$mode,
							(int)$offset,
							50
						);

						echo json_encode([
							'state' => $result['done'] ? 'done' : 'running',
							'processed' => $result['processed'],
							'total' => $result['total'],
							'created' => $result['created'],
							'updated' => $result['updated'],
							'photos' => $result['photos']
						], JSON_UNESCAPED_UNICODE);
					} catch (\Throwable $e) {
						http_response_code(500);

						echo json_encode([
							'state' => 'error',
							'message' => $e->getMessage()
						], JSON_UNESCAPED_UNICODE);
					}

					exit;
				}

				if (
					isset($_GET['action'])
					&& $_GET['action'] === 'start'
				) {
					header(
						'Content-Type: application/json; charset=utf-8'
					);
					header('Cache-Control: no-store');

					try {
						$fetcher =
							new \Kabano\Import\WriFetcher();
						$geojson = $fetcher->fetchAll();

						if (
							!isset($geojson['features'])
							|| !is_array($geojson['features'])
						) {
							throw new \RuntimeException(
								"Format GeoJSON inattendu."
							);
						}

						$tmpFolder = realpath(
							$config['public_folder'].'cache'
						);

						if ($tmpFolder === false) {
							throw new \RuntimeException(
								"Dossier public/cache introuvable."
							);
						}

						$tmpFolder = rtrim(
							$tmpFolder,
							DIRECTORY_SEPARATOR
						);
						$token = bin2hex(random_bytes(16));
						$tmpFile = $tmpFolder
							.DIRECTORY_SEPARATOR
							.'wri-import-'.$token.'.json';

						$json = json_encode(
							$geojson['features'],
							JSON_UNESCAPED_UNICODE
						);

						if (
							$json === false
							|| file_put_contents(
								$tmpFile,
								$json,
								LOCK_EX
							) === false
						) {
							throw new \RuntimeException(
								"Impossible d’enregistrer le JSON temporaire."
							);
						}

						$_SESSION['wri_import_file'] = $tmpFile;
						$_SESSION['wri_import_created'] = 0;
						$_SESSION['wri_import_updated'] = 0;

						echo json_encode([
							'state' => 'ready',
							'total' => count($geojson['features']),
							'processed' => 0
						], JSON_UNESCAPED_UNICODE);
					} catch (\Throwable $e) {
						http_response_code(500);

						echo json_encode([
							'state' => 'error',
							'message' => $e->getMessage()
						], JSON_UNESCAPED_UNICODE);
					}

					exit;
				}

				if (
					isset($_GET['action'])
					&& $_GET['action'] === 'batch'
				) {
					header(
						'Content-Type: application/json; charset=utf-8'
					);
					header('Cache-Control: no-store');

					try {
						$offset = filter_input(
							INPUT_GET,
							'offset',
							FILTER_VALIDATE_INT
						);

						$offset = $offset === false
							|| $offset === null
							|| $offset < 0
							? 0
							: $offset;

						if (
							!isset($_SESSION['wri_import_file'])
							|| !is_file($_SESSION['wri_import_file'])
						) {
							throw new \RuntimeException(
								"Session d’import WRI expirée."
							);
						}

						$tmpFile = $_SESSION['wri_import_file'];
						$featuresJson = file_get_contents($tmpFile);

						if ($featuresJson === false) {
							throw new \RuntimeException(
								"Impossible de lire le JSON temporaire."
							);
						}

						$features = json_decode(
							$featuresJson,
							true
						);

						if (!is_array($features)) {
							throw new \RuntimeException(
								"JSON temporaire invalide."
							);
						}

						if (!isset($_SESSION['wri_import_created'])) {
							$_SESSION['wri_import_created'] = 0;
						}

						if (!isset($_SESSION['wri_import_updated'])) {
							$_SESSION['wri_import_updated'] = 0;
						}

						$importer =
							new \Kabano\Import\WriImporter();

						$result = $importer->importBatch(
							$features,
							$offset,
							50,
							false
						);

						$_SESSION['wri_import_created']
							+= $result['created'];
						$_SESSION['wri_import_updated']
							+= $result['updated'];

						if ($result['done']) {
							unlink($tmpFile);
							unset(
								$_SESSION['wri_import_file'],
								$_SESSION['wri_import_created'],
								$_SESSION['wri_import_updated']
							);
						}

						echo json_encode([
							'state' => $result['done']
								? 'done'
								: 'running',
							'processed' => $result['processed'],
							'total' => $result['total'],
							'created'
								=> $_SESSION['wri_import_created']
									?? $result['created'],
							'updated'
								=> $_SESSION['wri_import_updated']
									?? $result['updated']
						], JSON_UNESCAPED_UNICODE);
					} catch (\Throwable $e) {
						http_response_code(500);

						echo json_encode([
							'state' => 'error',
							'message' => $e->getMessage()
						], JSON_UNESCAPED_UNICODE);
					}

					exit;
				}

				include(
					$config['views_folder']."d.admin.wri-import.html"
				);
			} else {
				$notfound = 1;
			}
			break;
		case 'prc-import':
			if ($user->rankIsHigher("moderator")) {
				require_once(
					$config['abs_root_folder']."src/Import/prc.php"
				);

				$head['title'] = "Import Pyrénées-Refuges";

				if (
					isset($_GET['action'])
					&& $_GET['action'] === 'start'
				) {
					header(
						'Content-Type: application/json; charset=utf-8'
					);
					header('Cache-Control: no-store');

					$tmpFile = null;

					try {
						if (
							isset($_SESSION['prc_import_file'])
							&& is_file($_SESSION['prc_import_file'])
						) {
							unlink($_SESSION['prc_import_file']);
						}

						unset(
							$_SESSION['prc_import_file'],
							$_SESSION['prc_import_total'],
							$_SESSION['prc_import_created'],
							$_SESSION['prc_import_updated']
						);

						$fetcher =
							new \Kabano\Import\PrcFetcher();
						$geojson = $fetcher->fetchAll();

						if (
							!isset($geojson['features'])
							|| !is_array($geojson['features'])
						) {
							throw new \RuntimeException(
								"Format GeoJSON inattendu reçu depuis Pyrenees-refuges."
							);
						}

						$tmpFile = tempnam(
							sys_get_temp_dir(),
							'kabano-prc-'
						);

						if ($tmpFile === false) {
							throw new \RuntimeException(
								"Impossible de créer le fichier temporaire PRC."
							);
						}

						$handle = fopen($tmpFile, 'wb');

						if ($handle === false) {
							throw new \RuntimeException(
								"Impossible d’ouvrir le fichier temporaire PRC."
							);
						}

						try {
							foreach ($geojson['features'] as $feature) {
								$line = json_encode(
									$feature,
									JSON_UNESCAPED_UNICODE
									| JSON_UNESCAPED_SLASHES
								);

								if ($line === false) {
									throw new \RuntimeException(
										"Impossible d’encoder un point PRC."
									);
								}

								if (fwrite($handle, $line."\n") === false) {
									throw new \RuntimeException(
										"Impossible d’écrire le fichier temporaire PRC."
									);
								}
							}
						} finally {
							fclose($handle);
						}

						$total = count($geojson['features']);

						unset($geojson);

						$_SESSION['prc_import_file'] = $tmpFile;
						$_SESSION['prc_import_total'] = $total;
						$_SESSION['prc_import_created'] = 0;
						$_SESSION['prc_import_updated'] = 0;

						echo json_encode([
							'state' => 'ready',
							'total' => $total,
							'processed' => 0
						], JSON_UNESCAPED_UNICODE);
					} catch (\Throwable $e) {
						if (
							$tmpFile !== null
							&& is_file($tmpFile)
						) {
							unlink($tmpFile);
						}

						http_response_code(500);

						echo json_encode([
							'state' => 'error',
							'message' => $e->getMessage()
						], JSON_UNESCAPED_UNICODE);
					}

					exit;
				}

				if (
					isset($_GET['action'])
					&& $_GET['action'] === 'batch'
				) {
					header(
						'Content-Type: application/json; charset=utf-8'
					);
					header('Cache-Control: no-store');

					try {
						$offset = filter_var(
							$_GET['offset'] ?? 0,
							FILTER_VALIDATE_INT
						);

						if (
							$offset === false
							|| $offset < 0
							|| !isset($_SESSION['prc_import_total'])
							|| $offset > $_SESSION['prc_import_total']
						) {
							throw new \InvalidArgumentException(
								"Position du lot PRC invalide."
							);
						}

						$tmpFile =
							$_SESSION['prc_import_file'] ?? null;

						if (
							!is_string($tmpFile)
							|| !is_file($tmpFile)
						) {
							throw new \RuntimeException(
								"Fichier temporaire PRC introuvable. Relance l’import."
							);
						}

						$total = (int)$_SESSION['prc_import_total'];
						$batchSize = 50;
						$handle = fopen($tmpFile, 'rb');

						if ($handle === false) {
							throw new \RuntimeException(
								"Impossible de lire le fichier temporaire PRC."
							);
						}

						$features = [];

						try {
							for ($lineNumber = 0; $lineNumber < $offset; $lineNumber++) {
								if (fgets($handle) === false) {
									throw new \RuntimeException(
										"Fin inattendue du fichier temporaire PRC."
									);
								}
							}

							for (
								$lineNumber = 0;
								$lineNumber < $batchSize
									&& ($line = fgets($handle)) !== false;
								$lineNumber++
							) {
								$feature = json_decode(
									$line,
									true
								);

								if (!is_array($feature)) {
									throw new \RuntimeException(
										"Une ligne du fichier temporaire PRC est invalide."
									);
								}

								$features[] = $feature;
							}
						} finally {
							fclose($handle);
						}

						$importer =
							new \Kabano\Import\PrcImporter();

						$result = $importer->importBatch(
							$features,
							$offset,
							false
						);

						$processed =
							$offset + $result['processed'];

						$_SESSION['prc_import_created'] =
							($_SESSION['prc_import_created'] ?? 0)
							+ $result['created'];

						$_SESSION['prc_import_updated'] =
							($_SESSION['prc_import_updated'] ?? 0)
							+ $result['updated'];

						$totalCreated =
							$_SESSION['prc_import_created'];
						$totalUpdated =
							$_SESSION['prc_import_updated'];

						$done = $processed >= $total;

						if ($done) {
							unlink($tmpFile);

							unset(
								$_SESSION['prc_import_file'],
								$_SESSION['prc_import_total'],
								$_SESSION['prc_import_created'],
								$_SESSION['prc_import_updated']
							);
						}

						echo json_encode([
							'state' => $done ? 'done' : 'running',
							'processed' => $processed,
							'total' => $total,
							'created' => $totalCreated,
							'updated' => $totalUpdated
						], JSON_UNESCAPED_UNICODE);
					} catch (\Throwable $e) {
						http_response_code(500);

						echo json_encode([
							'state' => 'error',
							'message' => $e->getMessage()
						], JSON_UNESCAPED_UNICODE);
					}

					exit;
				}

				include(
					$config['views_folder']
					."d.admin.prc-import.html"
				);
			} else {
				$notfound = 1;
			}
			break;
		case 'duplicate-pois':
			if ($user->rankIsHigher("moderator")) {
				require_once(
					$config['models_folder']."d.poi_duplicates.php"
				);

				$head['title'] = "Doublons de POI";
				$head['css'] = "d.index.css;d.admin.css";
				$duplicate_message = null;
				$duplicate_error = null;
				$duplicateCacheKey = 'poi_duplicates_cache';
				$duplicates_model = new \Kabano\PoiDuplicates();

				$forceDetection =
					$_SERVER['REQUEST_METHOD'] !== 'POST'
					&& ($_GET['refresh'] ?? '') === '1';

				if ($_SERVER['REQUEST_METHOD'] === 'POST') {
					$action = $_POST['action'] ?? '';
					$removedPoiId = null;

					try {
						if ($action === 'merge_by_permalink') {
							$mergeResult =
								$duplicates_model->mergeByPermalinks(
									(string)($_POST['keep_permalink'] ?? ''),
									(string)($_POST['remove_permalink'] ?? '')
								);

							$idA = $mergeResult['keep_id'];
							$idB = $mergeResult['remove_id'];
							$removedPoiId = $mergeResult['remove_id'];
							$duplicate_message =
								"Les deux POI ont été fusionnés.";
						} else {
							$idA = filter_var(
								$_POST['id_a'] ?? null,
								FILTER_VALIDATE_INT
							);
							$idB = filter_var(
								$_POST['id_b'] ?? null,
								FILTER_VALIDATE_INT
							);

							if (
								$idA === false
								|| $idB === false
								|| $idA === null
								|| $idB === null
								|| $idA < 1
								|| $idB < 1
								|| $idA === $idB
							) {
								throw new \InvalidArgumentException(
									"Identifiants de POI invalides."
								);
							}

							if ($action === 'dismiss') {
								$duplicates_model->dismiss(
									(int)$idA,
									(int)$idB,
									(int)$user->id
								);

								$duplicate_message =
									"Ce couple ne sera plus proposé.";
							} elseif ($action === 'merge') {
								$keepId = filter_var(
									$_POST['keep_id'] ?? null,
									FILTER_VALIDATE_INT
								);
								$removeId = filter_var(
									$_POST['remove_id'] ?? null,
									FILTER_VALIDATE_INT
								);

								if (
									$keepId === false
									|| $removeId === false
									|| $keepId === null
									|| $removeId === null
									|| !in_array(
										(int)$keepId,
										[(int)$idA, (int)$idB],
										true
									)
									|| !in_array(
										(int)$removeId,
										[(int)$idA, (int)$idB],
										true
									)
									|| (int)$keepId === (int)$removeId
								) {
									throw new \InvalidArgumentException(
										"Choix de fusion invalide."
									);
								}

								$duplicates_model->merge(
									(int)$keepId,
									(int)$removeId
								);

								$removedPoiId = (int)$removeId;
								$duplicate_message =
									"Les deux POI ont été fusionnés.";
							} else {
								throw new \InvalidArgumentException(
									"Action inconnue."
								);
							}
						}

						if (
							isset($_SESSION[$duplicateCacheKey])
							&& is_array($_SESSION[$duplicateCacheKey])
						) {
							$_SESSION[$duplicateCacheKey] = array_values(
								array_filter(
									$_SESSION[$duplicateCacheKey],
									static function ($pair) use (
										$idA,
										$idB,
										$removedPoiId
									): bool {
										if (!is_array($pair)) {
											return false;
										}

										$pairIdA =
											(int)($pair['id_a'] ?? 0);
										$pairIdB =
											(int)($pair['id_b'] ?? 0);

										if ($removedPoiId !== null) {
											return $pairIdA !== $removedPoiId
												&& $pairIdB !== $removedPoiId;
										}

										return !(
											(
												$pairIdA === (int)$idA
												&& $pairIdB === (int)$idB
											)
											|| (
												$pairIdA === (int)$idB
												&& $pairIdB === (int)$idA
											)
										);
									}
								)
							);
						}
					} catch (\Throwable $e) {
						error_log(
							"Erreur de gestion des doublons POI : "
							.$e->getMessage()
						);

						$duplicate_error =
							"L’opération n’a pas pu être effectuée.";
					}
				}

				if (
					$forceDetection
					|| !isset($_SESSION[$duplicateCacheKey])
					|| !is_array($_SESSION[$duplicateCacheKey])
				) {
					$_SESSION[$duplicateCacheKey] =
						$duplicates_model->detect();
				}

				$duplicates = $_SESSION[$duplicateCacheKey];

				include(
					$config['views_folder']
					."d.admin.duplicate-pois.html"
				);
			} else {
				$notfound = 1;
			}
			break;
		case 'ignored-duplicate-pois':
			if ($user->rankIsHigher("moderator")) {
				require_once(
					$config['models_folder']."d.poi_duplicates.php"
				);

				$head['title'] = "Doublons ignorés";
				$head['css'] = "d.index.css;d.admin.css";
				$ignored_duplicate_message = null;
				$ignored_duplicate_error = null;
				$duplicates_model = new \Kabano\PoiDuplicates();

				if (
					$_SERVER['REQUEST_METHOD'] === 'POST'
					&& ($_POST['action'] ?? '') === 'remove'
				) {
					$idLow = filter_var(
						$_POST['id_low'] ?? null,
						FILTER_VALIDATE_INT
					);
					$idHigh = filter_var(
						$_POST['id_high'] ?? null,
						FILTER_VALIDATE_INT
					);

					try {
						if (
							$idLow === false
							|| $idHigh === false
							|| $idLow === null
							|| $idHigh === null
							|| $idLow < 1
							|| $idHigh < 1
							|| $idLow === $idHigh
						) {
							throw new \InvalidArgumentException(
								"Identifiants de POI invalides."
							);
						}

						$duplicates_model->removeDismissed(
							(int)$idLow,
							(int)$idHigh
						);

						unset($_SESSION['poi_duplicates_cache']);

						$ignored_duplicate_message =
							"Cette paire a été retirée de la liste d’ignorage.";
					} catch (\Throwable $e) {
						error_log(
							"Erreur de suppression d’un doublon ignoré : "
							.$e->getMessage()
						);

						$ignored_duplicate_error =
							"La suppression n’a pas pu être effectuée.";
					}
				}

				$ignored_duplicates =
					$duplicates_model->listDismissed();

				include(
					$config['views_folder']
					."d.admin.ignored-duplicate-pois.html"
				);
			} else {
				$notfound = 1;
			}
			break;
		default:
			$notfound = 1;
		break;
	}
}
else if($user->rankIsHigher("moderator")) {
	$head['title'] = "Administration";
	include ($config['views_folder']."d.admin.html");
}
else {
	$notfound = 1;
}

// Fonctions de mise en forme

// Icône FontAwesome selon le type MIME.
function getFontAwesomeIcon($mimeType) {
	$icons = [
		'application/pdf' => 'fa-file-pdf',
		'image/jpeg' => 'fa-file-image',
		'image/png' => 'fa-file-image',
		'application/zip' => 'fa-file-archive',
		'text/plain' => 'fa-file-alt',
		'application/vnd.ms-excel' => 'fa-file-excel',
		'application/msword' => 'fa-file-word',
		'video/mp4' => 'fa-file-video',
		'audio/mpeg' => 'fa-file-audio',
	];

    return $icons[$mimeType] ?? 'fa-file'; // Default
}

// Formatte une taille en octets selon la locale.
function formatBytes($bytes, $locale = 'en', $precision = 2) {
	$unitMap = [
		'en' => ['B', 'KB', 'MB', 'GB', 'TB', 'PB'],
		'fr' => ['o', 'Ko', 'Mo', 'Go', 'To', 'Po']
	];

	$locale = explode('_', $locale)[0];
	$units = $unitMap[$locale] ?? $unitMap['en'];

	if ($bytes == 0) {
		return '0 ' . $units[0];
	}

	$power = floor(log($bytes, 1024));
	$formatted = round($bytes / pow(1024, $power), $precision);

	return $formatted . ' ' . $units[$power];
}
