<?php


require_once 'helper/BaseAPI.php';
require_once __DIR__ . '/../../helpers/signed_url.php';

class FilesAPI extends BaseAPI {
    private $uploadDir;
    private $allowedTypes = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'txt', 'csv', 'zip', 'html'];
    private $maxFileSize = 10 * 1024 * 1024;

    public function __construct() {
        parent::__construct('2');
        $this->uploadDir = $this->getProjectDirectory();
        $this->ensureUploadDir();
    }

    public function handleRequest() {
        $method = $_SERVER['REQUEST_METHOD'];
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $parts = explode('/', trim($path, '/'));
        // Everything after /api/v1/files — a file id itself can contain slashes
        // (it's folder/name, e.g. "2026/11/x.pdf"), so this must stay joined,
        // never reduced to a single path segment like $parts[3].
        $rest = array_slice($parts, 3);

        $this->logApiCall('files', $method);

        switch ($method) {
            case 'GET':
                if ($rest === ['zip']) {
                    $this->zipFolder();
                } elseif (count($rest) >= 2 && end($rest) === 'download-url') {
                    $this->getDownloadUrl(implode('/', array_slice($rest, 0, -1)));
                } else {
                    $this->listFiles();
                }
                break;
            case 'POST':
                if ($rest === ['upload']) {
                    $this->uploadFile();
                } elseif ($rest === ['zip']) {
                    $this->zipFiles();
                } else {
                    $this->sendError('Not found', 404);
                }
                break;
            case 'DELETE':
                if (!empty($rest)) {
                    $this->deleteFile(implode('/', $rest));
                } else {
                    $this->sendError('File id required', 400);
                }
                break;
            default:
                $this->sendError('Method not allowed', 405);
        }
    }

    private function ensureUploadDir() {
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }

    private function generateUUID() {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    private function sanitizeFolder($folder) {
        $folder = str_replace('\\', '/', $folder);
        $parts = array_filter(explode('/', $folder), function ($p) {
            return $p !== '' && $p !== '.' && $p !== '..';
        });
        $safeParts = array_map(function ($p) {
            return preg_replace('/[^a-zA-Z0-9_-]/', '_', $p);
        }, $parts);
        return implode('/', $safeParts);
    }

    private function uploadFile() {
        if (!isset($_FILES['file'])) {
            $this->sendError('No file uploaded', 400);
        }

        $file = $_FILES['file'];
        $folder = $this->sanitizeFolder($_POST['folder'] ?? '');

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $this->sendError('File upload error: ' . $file['error'], 400);
        }

        if ($file['size'] > $this->maxFileSize) {
            $this->sendError('File too large. Maximum size is 10MB', 400);
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, $this->allowedTypes)) {
            $this->sendError('File type not allowed. Allowed types: ' . implode(', ', $this->allowedTypes), 400);
        }

        $targetDir = $this->uploadDir;
        if ($folder) {
            $targetDir .= $folder . '/';
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }
        }

        $uuid = $this->generateUUID();
        $fileName = $extension ? $uuid . '.' . $extension : $uuid;
        $targetPath = $targetDir . $fileName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            $this->sendError('Failed to save file', 500);
        }

        $relativePath = ($folder ? $folder . '/' : '') . $fileName;
        $this->saveFileInfo($relativePath, $file['name'], $file['size'], $folder);

        $this->sendSuccess([
            'id' => $relativePath,
            'filename' => $fileName,
            'original_name' => $file['name'],
            'size' => $file['size'],
            'folder' => $folder,
            'url' => $this->getFileUrl($relativePath)
        ], 'File uploaded successfully');
    }

    private function listFiles() {
        $folder = $this->sanitizeFolder($_GET['folder'] ?? '');
        $files = [];

        $searchDir = $this->uploadDir;
        if ($folder) {
            $searchDir .= $folder . '/';
        }

        if (is_dir($searchDir)) {
            $items = scandir($searchDir);
            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || $item === '.files_meta.json' || $item === '.zips') continue;

                $fullPath = $searchDir . $item;
                $isDir = is_dir($fullPath);
                $relativePath = ($folder ? $folder . '/' : '') . $item;

                $files[] = [
                    'id' => $isDir ? null : $relativePath,
                    'name' => $item,
                    'type' => $isDir ? 'directory' : 'file',
                    'size' => $isDir ? null : filesize($fullPath),
                    'modified' => date('Y-m-d H:i:s', filemtime($fullPath)),
                    'url' => $isDir ? null : $this->getFileUrl($relativePath)
                ];
            }
        }

        $this->sendSuccess($files);
    }

    private function deleteFile($fileId) {
        $file = $this->findFileById($fileId);

        if (!$file) {
            $this->sendError('File not found', 404);
        }

        $filePath = $this->uploadDir . $fileId;

        if (file_exists($filePath)) {
            if (unlink($filePath)) {
                $this->removeFileInfo($fileId);
                $this->sendSuccess(null, 'File deleted successfully');
            } else {
                $this->sendError('Failed to delete file', 500);
            }
        } else {
            $this->sendError('File not found', 404);
        }
    }

    // Zips everything physically in a folder. Simple, but has no idea which
    // files are still "active" in the caller's own data model — a caller that
    // deletes records (and should, but may not, delete the matching file) will
    // see orphaned files in here too. zipFiles() is the precise alternative.
    private function zipFolder() {
        $folder = $this->sanitizeFolder($_GET['folder'] ?? '');
        if ($folder === '') {
            $this->sendError('folder is required', 400);
        }

        $sourceDir = $this->uploadDir . $folder . '/';
        if (!is_dir($sourceDir)) {
            $this->sendError('Folder not found', 404);
        }

        $items = [];
        foreach (scandir($sourceDir) as $item) {
            if ($item === '.' || $item === '..' || $item === '.files_meta.json') continue;
            if (is_file($sourceDir . $item)) {
                $items[$item] = $sourceDir . $item;
            }
        }

        $this->buildAndSendZip($items, str_replace('/', '_', $folder) . '.zip');
    }

    // Zips an explicit list of file ids (as returned by upload()/list()) — lets a
    // caller that tracks its own "active" set (e.g. rows in a database table)
    // zip exactly those, instead of whatever a folder happens to contain.
    private function zipFiles() {
        $data = json_decode(file_get_contents('php://input'), true);
        $fileIds = is_array($data['files'] ?? null) ? $data['files'] : [];
        if (empty($fileIds)) {
            $this->sendError('files (a non-empty array of file ids) is required', 400);
        }

        $items = [];
        foreach ($fileIds as $fileId) {
            $fileId = (string) $fileId;
            $fullPath = $this->uploadDir . $fileId;
            if ($this->findFileById($fileId) && is_file($fullPath)) {
                $items[basename($fileId)] = $fullPath;
            }
        }

        $zipName = substr(md5(implode(',', $fileIds)), 0, 16) . '.zip';
        $this->buildAndSendZip($items, $zipName);
    }

    private function buildAndSendZip($items, $zipName) {
        $zipDir = $this->uploadDir . '.zips/';
        if (!is_dir($zipDir)) {
            mkdir($zipDir, 0755, true);
        }
        $zipPath = $zipDir . $zipName;

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->sendError('Failed to create zip', 500);
        }

        $count = 0;
        foreach ($items as $archiveName => $fullPath) {
            $zip->addFile($fullPath, $archiveName);
            $count++;
        }
        $zip->close();

        if ($count === 0) {
            unlink($zipPath);
            $this->sendError('No files to zip', 400);
        }

        $this->sendSuccess([
            'url' => $this->getFileUrl('.zips/' . $zipName),
            'fileCount' => $count
        ]);
    }

    private function getDownloadUrl($fileId) {
        $file = $this->findFileById($fileId);

        if (!$file) {
            $this->sendError('File not found', 404);
        }

        $this->sendSuccess(['downloadUrl' => $this->getFileUrl($fileId)]);
    }

    private function getFileUrl($relativePath) {
        $generator = new SignedUrlGenerator();
        $signed = $generator->generateSignedUrl($relativePath, 3600, $this->projectID);
        return $signed['url'];
    }

    private function getProjectDirectory() {
        return '/var/www/api.fringelo.com/project_filesystems/' . $this->projectID . '/';
    }

    private function saveFileInfo($relativePath, $originalName, $size, $folder) {
        $metaFile = $this->uploadDir . '.files_meta.json';
        $meta = [];

        if (file_exists($metaFile)) {
            $meta = json_decode(file_get_contents($metaFile), true) ?: [];
        }

        $meta[$relativePath] = [
            'original_name' => $originalName,
            'size' => $size,
            'folder' => $folder,
            'created_at' => date('Y-m-d H:i:s'),
            'project_id' => $this->projectID,
            'user_id' => $this->userID
        ];

        file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT));
    }

    private function removeFileInfo($relativePath) {
        $metaFile = $this->uploadDir . '.files_meta.json';

        if (file_exists($metaFile)) {
            $meta = json_decode(file_get_contents($metaFile), true) ?: [];

            if (isset($meta[$relativePath])) {
                unset($meta[$relativePath]);
                file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT));
            }
        }
    }

    private function findFileById($relativePath) {
        $metaFile = $this->uploadDir . '.files_meta.json';

        if (file_exists($metaFile)) {
            $meta = json_decode(file_get_contents($metaFile), true) ?: [];

            if (isset($meta[$relativePath])) {
                return $meta[$relativePath];
            }
        }

        return null;
    }
}

$api = new FilesAPI();
$api->handleRequest();
