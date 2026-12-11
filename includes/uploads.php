<?php
// profile photos: checked by content, saved under a random name
const AVATAR_DIR = 'uploads/avatars';
const AVATAR_MAX_BYTES = 2 * 1024 * 1024;
const AVATAR_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

// returns [path, null] on success or [null, error message]
function save_avatar(array $file, int $userId): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, 'Choose a photo to upload.'];
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > AVATAR_MAX_BYTES) {
        return [null, 'The photo is larger than 2 MB. Choose a smaller one.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return [null, 'The upload didn’t finish. Please try again.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $size = @getimagesize($file['tmp_name']);
    if (!isset(AVATAR_TYPES[$mime]) || !$size || $size[0] < 1 || $size[1] < 1) {
        return [null, 'Use a JPG, PNG or WebP image.'];
    }
    $dir = dirname(__DIR__) . '/' . AVATAR_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('Avatar folder could not be created: ' . $dir);
    }
    $name = $userId . '-' . bin2hex(random_bytes(8)) . '.' . AVATAR_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Avatar could not be moved into ' . $dir);
    }
    return [AVATAR_DIR . '/' . $name, null];
}

// only deletes files inside the avatar folder
function delete_avatar(?string $path): void
{
    if ($path && strpos($path, AVATAR_DIR . '/') === 0 && basename($path) === substr($path, strlen(AVATAR_DIR) + 1)) {
        $full = dirname(__DIR__) . '/' . $path;
        if (is_file($full)) unlink($full);
    }
}

function avatar_html(array $user, string $class = ''): string
{
    if (!empty($user['photo_path'])) {
        return '<img class="avatar avatar-photo ' . $class . '" src="' . e($user['photo_path']) . '" alt="" width="36" height="36">';
    }
    $parts = preg_split('/\s+/', preg_replace('/^(Dr|Engr|Prof|Mr|Ms|Mrs)\.?\s+/i', '', $user['full_name']));
    $initials = strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
    return '<span class="avatar avatar-' . e($user['role']) . ' ' . $class . '" aria-hidden="true">' . e($initials) . '</span>';
}
