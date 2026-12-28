<?php
// Visitor uploads are never served from the public document root.
class VmsUploadException extends RuntimeException {}

function vms_path_is_within($path, $root) {
    $path = rtrim(str_replace('\\', '/', $path), '/');
    $root = rtrim(str_replace('\\', '/', $root), '/');
    if (DIRECTORY_SEPARATOR === '\\') {
        $path = strtolower($path);
        $root = strtolower($root);
    }
    return $path === $root || strpos($path, $root . '/') === 0;
}

function vms_private_upload_root() {
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if (!is_string($documentRoot) || $documentRoot === '') throw new RuntimeException('Document root is unknown.');
    $webRoot = realpath($documentRoot);
    $appRoot = realpath(__DIR__ . '/..');
    if (!$webRoot || !$appRoot) throw new RuntimeException('Storage configuration unavailable.');
    $configured = getenv('VMS_PRIVATE_UPLOAD_DIR');
    // Default to a sibling of the outermost known web/application directory.
    $outer = vms_path_is_within($appRoot, $webRoot) ? $webRoot : $appRoot;
    if (!$configured) {
        $configured = dirname($outer) . DIRECTORY_SEPARATOR .
            'vms-private-uploads-' . substr(hash('sha256', $appRoot), 0, 16);
    }
    if (!preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $configured)) {
        throw new RuntimeException('Private storage requires an absolute path.');
    }
    $configured = rtrim($configured, '/\\');
    $parent = realpath(dirname($configured));
    if (!$parent || in_array(basename($configured), ['.', '..', ''], true)) {
        throw new RuntimeException('Private storage parent must exist.');
    }
    $target = $parent . DIRECTORY_SEPARATOR . basename($configured);
    if (vms_path_is_within($target, $webRoot) || vms_path_is_within($target, $appRoot)
        || vms_path_is_within($webRoot, $target) || vms_path_is_within($appRoot, $target)
        || is_link($target)) {
        throw new RuntimeException('Private storage must be isolated from web and application directories.');
    }
    if (!is_dir($target) && !@mkdir($target, 0700) && !is_dir($target)) {
        throw new RuntimeException('Unable to create private storage.');
    }
    $root = realpath($target);
    if (!$root || is_link($target) || vms_path_is_within($root, $webRoot)
        || vms_path_is_within($root, $appRoot)
        || vms_path_is_within($webRoot, $root) || vms_path_is_within($appRoot, $root)
        || !is_writable($root) || !is_readable($root)) {
        throw new RuntimeException('Private storage is inaccessible.');
    }
    $permissions = fileperms($root);
    if (DIRECTORY_SEPARATOR !== '\\' && ($permissions === false || ($permissions & 0077) !== 0)) {
        throw new RuntimeException('Private storage must have owner-only permissions.');
    }
    return $root;
}

// Returns a storage token only for files created by this request.
function vms_store_upload($field, $file, &$created) {
    $allow = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
    if ($field === 'visitor_doc') $allow['application/pdf'] = 'pdf';
    if ($file === null) return null;
    if (!is_array($file) || !isset($file['error']) || !is_int($file['error'])) {
        throw new VmsUploadException('Invalid upload.');
    }
    if ($file['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name']) ||
        !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new VmsUploadException('Upload failed. Select a valid file up to 5 MB.');
    }
    $tmp = $file['tmp_name'];
    $bytes = filesize($tmp);
    if ($bytes === false || $bytes <= 0 || $bytes > 5 * 1024 * 1024) {
        throw new VmsUploadException('File must be between 1 byte and 5 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!isset($allow[$mime])) throw new VmsUploadException('Unsupported file type.');
    if ($mime === 'application/pdf') {
        if (file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
            throw new VmsUploadException('Invalid PDF.');
        }
    } else {
        $dimensions = @getimagesize($tmp);
        if (!$dimensions || ($dimensions['mime'] ?? '') !== $mime ||
            $dimensions[0] < 1 || $dimensions[1] < 1 ||
            $dimensions[0] > 10000 || $dimensions[1] > 10000 ||
            $dimensions[0] * $dimensions[1] > 25000000) {
            throw new VmsUploadException('Invalid or oversized image.');
        }
    }
    $root = vms_private_upload_root();
    do {
        $name = bin2hex(random_bytes(32)) . '.' . $allow[$mime];
        $destination = $root . DIRECTORY_SEPARATOR . $name;
    } while (file_exists($destination) || is_link($destination));
    if (!move_uploaded_file($tmp, $destination)) throw new RuntimeException('Unable to store upload.');
    $created[] = $destination;
    if (DIRECTORY_SEPARATOR !== '\\' && !chmod($destination, 0600)) {
        throw new RuntimeException('Unable to restrict file permissions.');
    }
    return 'vms-private:' . $name;
}

function vms_private_upload_name($token) {
    if (!is_string($token) || !preg_match('/\Avms-private:([a-f0-9]{64}\.(?:jpg|png|pdf))\z/', $token, $matches)) {
        return null;
    }
    return $matches[1];
}

function vms_private_upload_path($token) {
    $name = vms_private_upload_name($token);
    if ($name === null) return null; // Legacy public paths are deliberately not proxied.
    $root = vms_private_upload_root();
    $candidate = $root . DIRECTORY_SEPARATOR . $name;
    if (is_link($candidate) || !is_file($candidate)) return null;
    $path = realpath($candidate);
    return $path && vms_path_is_within($path, $root) ? $path : null;
}
