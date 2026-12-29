<?php

class ContentUploadException extends RuntimeException {}

/** 공개 이미지의 JPEG 변환 실패 (변환 기능 없음, 한도 초과, 손상된 원본) */
class ContentJpegException extends RuntimeException {}

class ContentStorage
{
    public const GALLERY_MAX_PIXELS = 20000000;
    /** JPEG 변환 한도: 저장 이미지는 긴 변 1600px 이하(최대 256만 화소)라 여유를 둔 값. GD 메모리 약 32MB */
    public const JPEG_MAX_PIXELS = 4000000;
    /** 인스타그램이 받는 최대 크기 */
    public const JPEG_MAX_BYTES = 8388608;
    /** 바꾸면 pathForJpeg()의 이름도 함께 바뀌어 옛 캐시를 쓰지 않는다 */
    private const JPEG_QUALITY = 95;
    protected string $root;
    protected string $staging;
    private $uploadMover;

    public function __construct(string $root, ?callable $uploadMover = null)
    {
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new ContentUploadException('Storage is unavailable.');
        }
        $this->root = rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->staging = $this->root . DIRECTORY_SEPARATOR . '.staging';
        if (!is_dir($this->staging) && !@mkdir($this->staging, 0700, true) && !is_dir($this->staging)) {
            throw new ContentUploadException('Staging storage is unavailable.');
        }
        @chmod($this->staging, 0700);
        $this->uploadMover = $uploadMover ?: static function (string $from, string $to): bool {
            return move_uploaded_file($from, $to);
        };
    }

    public function stageCover(array $upload, string $altText): array
    {
        return $this->stageImage($upload, $altText, 'cover');
    }

    /** 카드뉴스 갤러리 한 장: 표지와 같은 검증·webp 재인코딩, 용도만 gallery */
    public function stageGalleryImage(array $upload, string $altText): array
    {
        return $this->stageImage($upload, $altText, 'gallery');
    }

    /** 스테이징된 이미지(원본과 480·960 축소본)를 새 저장 이름으로 복제한다. 갤러리 첫 장을 표지로도 쓸 때 사용 */
    public function duplicateStaged(array $staged, string $purpose): array
    {
        if (!in_array($purpose, ['cover', 'gallery'], true)) {
            throw new ContentUploadException('Invalid staged purpose.');
        }
        $source = (string)($staged['staged_path'] ?? '');
        if (!is_file($source) || dirname($source) !== $this->staging) {
            throw new ContentUploadException('Invalid staged file.');
        }
        $storageName = bin2hex(random_bytes(32));
        $copy = $staged;
        $copy['purpose'] = $purpose;
        $copy['storage_name'] = $storageName;
        $copy['staged_path'] = $this->staging . DIRECTORY_SEPARATOR . $storageName;
        $copy['variants'] = [];
        $written = [];
        try {
            $written[] = $copy['staged_path'];  // 복제가 부분 파일을 남기고 실패해도 지우도록 먼저 등록
            if (!@copy($source, $copy['staged_path'])) throw new ContentUploadException('Staged file could not be copied.');
            @chmod($copy['staged_path'], 0600);
            foreach (($staged['variants'] ?? []) as $width => $variant) {
                $variantSource = (string)($variant['staged_path'] ?? '');
                if (!is_file($variantSource) || dirname($variantSource) !== $this->staging) {
                    throw new ContentUploadException('Invalid staged file.');
                }
                $variantName = $this->variantStorageName($storageName, (int)$width);
                $variantPath = $this->staging . DIRECTORY_SEPARATOR . $variantName;
                $written[] = $variantPath;
                if (!@copy($variantSource, $variantPath)) throw new ContentUploadException('Staged file could not be copied.');
                @chmod($variantPath, 0600);
                $copy['variants'][$width] = array_replace($variant, ['staged_path' => $variantPath, 'storage_name' => $variantName]);
            }
        } catch (Throwable $error) {
            foreach ($written as $path) {
                if (is_file($path)) @unlink($path);
            }
            throw $error;
        }
        return $copy;
    }

    private function stageImage(array $upload, string $altText, string $purpose): array
    {
        $this->assertUpload($upload, 5 * 1024 * 1024);
        $source = (string)$upload['tmp_name'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($source);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new ContentUploadException('Unsupported cover image.');
        }
        $dimensions = @getimagesize($source);
        if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 6000 || $dimensions[1] > 6000) {
            throw new ContentUploadException('Invalid cover dimensions.');
        }
        // 갤러리는 여러 장을 한 요청에서 GD로 풀므로 픽셀 수를 제한한다(메모리 초과 fatal 방지). 표지 한도는 그대로
        if ($purpose === 'gallery' && $dimensions[0] * $dimensions[1] > self::GALLERY_MAX_PIXELS) {
            throw new ContentUploadException('Gallery image has too many pixels.');
        }

        $rawPath = $this->staging . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.upload';
        if (!(($this->uploadMover)($source, $rawPath))) {
            throw new ContentUploadException('Cover upload could not be staged.');
        }
        @chmod($rawPath, 0600);
        $image = false;
        $stagedPaths = [];
        try {
            $image = $this->decodeImage($rawPath, $mime);
            if ($image === false) {
                throw new ContentUploadException('Cover image could not be decoded.');
            }
            if ($mime === 'image/jpeg') {
                $image = $this->orientJpeg($image, $rawPath);
            }
            $sourceWidth = imagesx($image);
            $sourceHeight = imagesy($image);
            $scale = min(1, 1600 / max($sourceWidth, $sourceHeight));
            $width = max(1, (int)round($sourceWidth * $scale));
            $height = max(1, (int)round($sourceHeight * $scale));
            $storageName = bin2hex(random_bytes(32));
            $stagedPath = $this->staging . DIRECTORY_SEPARATOR . $storageName;
            $stagedPaths[] = $stagedPath;
            $this->writeResizedWebp($image, $sourceWidth, $sourceHeight, $width, $height, $stagedPath);

            $variants = [];
            foreach ([480, 960] as $variantWidth) {
                if ($variantWidth >= $width) {
                    continue;
                }
                $variantHeight = max(1, (int)round($height * ($variantWidth / $width)));
                $variantName = $this->variantStorageName($storageName, $variantWidth);
                $variantPath = $this->staging . DIRECTORY_SEPARATOR . $variantName;
                $stagedPaths[] = $variantPath;
                $this->writeResizedWebp($image, $sourceWidth, $sourceHeight, $variantWidth, $variantHeight, $variantPath);
                $variants[$variantWidth] = [
                    'staged_path' => $variantPath,
                    'storage_name' => $variantName,
                    'width' => $variantWidth,
                    'height' => $variantHeight,
                ];
            }
            return [
                'staged_path' => $stagedPath,
                'purpose' => $purpose,
                'storage_name' => $storageName,
                'original_name' => $this->safeOriginalName((string)$upload['name']),
                'mime' => 'image/webp',
                'byte_size' => filesize($stagedPath),
                'sha256' => hash_file('sha256', $stagedPath),
                'width' => $width,
                'height' => $height,
                'alt_text' => trim($altText),
                'variants' => $variants,
            ];
        } catch (Throwable $error) {
            foreach ($stagedPaths as $path) {
                if (is_file($path)) @unlink($path);
            }
            throw $error;
        } finally {
            if (is_file($rawPath)) @unlink($rawPath);
            if ($image !== false) @imagedestroy($image);
        }
    }

    public function stageAttachment(array $upload): array
    {
        $this->assertUpload($upload, 20 * 1024 * 1024);
        $source = (string)$upload['tmp_name'];
        $originalName = $this->safeOriginalName((string)$upload['name']);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = ['pdf', 'hwp', 'hwpx', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip'];
        if (!in_array($extension, $allowed, true)) {
            throw new ContentUploadException('Unsupported attachment extension.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($source);
        $prefix = (string)file_get_contents($source, false, null, 0, 8);
        $isZip = substr($prefix, 0, 4) === "PK\x03\x04" || substr($prefix, 0, 4) === "PK\x05\x06" || substr($prefix, 0, 4) === "PK\x07\x08";
        $isOle = $prefix === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
        $isPdf = substr($prefix, 0, 5) === '%PDF-';

        if ($extension === 'pdf') {
            if (!$isPdf || $mime !== 'application/pdf') {
                throw new ContentUploadException('Attachment content does not match PDF.');
            }
        } elseif (in_array($extension, ['hwp', 'doc', 'xls', 'ppt'], true)) {
            $oleMimes = ['application/x-ole-storage', 'application/vnd.ms-office', 'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'application/x-hwp', 'application/vnd.hancom.hwp', 'application/octet-stream'];
            if (!$isOle || !in_array($mime, $oleMimes, true)) {
                throw new ContentUploadException('Attachment content does not match its document type.');
            }
        } else {
            $zipMimes = ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'];
            if (!$isZip || !in_array($mime, $zipMimes, true)) {
                throw new ContentUploadException('Attachment content does not match a ZIP container.');
            }
            $this->inspectZip($source, $extension);
        }

        $storageName = bin2hex(random_bytes(32));
        $stagedPath = $this->staging . DIRECTORY_SEPARATOR . $storageName;
        if (!(($this->uploadMover)($source, $stagedPath))) {
            throw new ContentUploadException('Attachment upload could not be staged.');
        }
        @chmod($stagedPath, 0600);
        return [
            'staged_path' => $stagedPath,
            'purpose' => 'attachment',
            'storage_name' => $storageName,
            'original_name' => $originalName,
            'mime' => $mime,
            'byte_size' => filesize($stagedPath),
            'sha256' => hash_file('sha256', $stagedPath),
            'width' => null,
            'height' => null,
            'alt_text' => null,
        ];
    }

    public function stageForType(string $type, array $upload, string $altText = ''): array
    {
        if (in_array($type, ['activity','article','notice'], true)) {
            return $this->stageCover($upload, $altText);
        }
        if ($type === 'resource') {
            return $this->stageAttachment($upload);
        }
        throw new ContentUploadException('This content type does not accept uploads.');
    }

    public function promote(array $staged): array
    {
        $items = [[
            'storage_name' => (string)($staged['storage_name'] ?? ''),
            'staged_path' => (string)($staged['staged_path'] ?? ''),
        ]];
        foreach (($staged['variants'] ?? []) as $variant) {
            $items[] = $variant;
        }
        foreach ($items as $item) {
            if (!preg_match('/^[a-f0-9]{64}$/', (string)($item['storage_name'] ?? ''))
                || !is_file((string)($item['staged_path'] ?? ''))
                || dirname((string)$item['staged_path']) !== $this->staging) {
                throw new ContentUploadException('Invalid staged file.');
            }
        }
        $promoted = [];
        try {
            foreach ($items as $item) {
                $destination = $this->root . DIRECTORY_SEPARATOR . $item['storage_name'];
                if (!@rename($item['staged_path'], $destination)) {
                    throw new ContentUploadException('Staged file could not be promoted.');
                }
                @chmod($destination, 0600);
                $promoted[] = $destination;
            }
        } catch (Throwable $error) {
            foreach ($promoted as $path) {
                if (is_file($path)) @unlink($path);
            }
            throw $error;
        }
        $stored = $staged;
        unset($stored['staged_path']);
        foreach ($stored['variants'] ?? [] as &$variant) {
            unset($variant['staged_path']);
        }
        unset($variant);
        return $stored;
    }

    public function discard(array $staged): void
    {
        $paths = [(string)($staged['staged_path'] ?? '')];
        foreach (($staged['variants'] ?? []) as $variant) {
            $paths[] = (string)($variant['staged_path'] ?? '');
        }
        foreach ($paths as $path) {
            if ($path !== '' && dirname($path) === $this->staging && is_file($path)) @unlink($path);
        }
    }

    /** fatal 등으로 남은 오래된 스테이징 파일을 지운다(잠금 파일 제외). 지운 개수 */
    public function sweepStaging(int $maxAgeSeconds = 3600): int
    {
        $removed = 0;
        $cutoff = time() - max(60, $maxAgeSeconds);
        foreach (scandir($this->staging) ?: [] as $name) {
            if ($name === '.' || $name === '..' || substr($name, -5) === '.lock') continue;
            $path = $this->staging . DIRECTORY_SEPARATOR . $name;
            if (is_file($path) && (int)@filemtime($path) < $cutoff && @unlink($path)) $removed++;
        }
        return $removed;
    }

    public function remove(string $storageName): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $storageName)) {
            return false;
        }
        $lock = $this->acquireStorageLock($storageName);
        if ($lock === false) return false;
        try {
            $removed = true;
            foreach (array_merge([$storageName], array_map(function (int $width) use ($storageName): string {
                return $this->variantStorageName($storageName, $width);
            }, [480, 960])) as $name) {
                $path = $this->root . DIRECTORY_SEPARATOR . $name;
                if (is_file($path) && !@unlink($path)) $removed = false;
            }
            $jpegPath = $this->pathForJpeg($storageName);
            if ($jpegPath !== null && is_file($jpegPath) && !@unlink($jpegPath)) $removed = false;
            return $removed;
        } finally {
            $this->releaseStorageLock($lock);
        }
    }

    public function pathFor(string $storageName): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $storageName)) {
            return null;
        }
        return $this->root . DIRECTORY_SEPARATOR . $storageName;
    }

    public function pathForVariant(string $storageName, int $width): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $storageName) || !in_array($width, [480, 960], true)) {
            return null;
        }
        return $this->root . DIRECTORY_SEPARATOR . $this->variantStorageName($storageName, $width);
    }

    public function ensureVariant(string $storageName, int $width): ?string
    {
        $destination = $this->pathForVariant($storageName, $width);
        if ($destination === null) return null;
        $lock = $this->acquireStorageLock($storageName);
        if ($lock === false) {
            error_log('Image variant regeneration failed');
            return null;
        }
        $temporary = '';
        $image = false;
        try {
            if (is_file($destination)) return $destination;
            $source = $this->pathFor($storageName);
            if ($source === null || !is_file($source)) return null;
            $image = @imagecreatefromwebp($source);
            if ($image === false) return null;
            $sourceWidth = imagesx($image);
            $sourceHeight = imagesy($image);
            if ($sourceWidth <= $width || $sourceHeight < 1) return null;
            $height = max(1, (int)round($sourceHeight * ($width / $sourceWidth)));
            $temporary = $this->staging . DIRECTORY_SEPARATOR . bin2hex(random_bytes(32));
            $this->writeResizedWebp($image, $sourceWidth, $sourceHeight, $width, $height, $temporary);
            if (!@rename($temporary, $destination)) {
                throw new ContentUploadException('Image variant could not be stored.');
            }
            @chmod($destination, 0600);
            return $destination;
        } catch (Throwable $error) {
            error_log('Image variant regeneration failed');
            return null;
        } finally {
            if ($image !== false) imagedestroy($image);
            if ($temporary !== '' && is_file($temporary)) @unlink($temporary);
            $this->releaseStorageLock($lock);
        }
    }

    /** JPEG 사본 자리: 축소본과 같은 저장소(문서 루트 밖)에 이미지마다 하나 */
    public function pathForJpeg(string $storageName): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $storageName)) return null;
        return $this->root . DIRECTORY_SEPARATOR . hash('sha256', $storageName . ':jpeg-q' . self::JPEG_QUALITY);
    }

    /**
     * 저장 이미지를 같은 크기의 JPEG로 돌려준다. 공개 여부는 부르는 쪽이 먼저 확인한다.
     * 사본이 있으면 그것을, 없으면 변환해 저장한다. 잠금·저장에 실패해도 변환한 내용은 돌려준다.
     */
    public function jpegContents(string $storageName): string
    {
        $source = $this->pathFor($storageName);
        $cache = $this->pathForJpeg($storageName);
        if ($source === null || $cache === null) throw new ContentJpegException('Invalid storage name.');
        $lock = $this->acquireStorageLock($storageName);
        try {
            $cached = is_file($cache) ? @file_get_contents($cache) : false;
            // 앞뒤 표식이 온전한 사본만 쓴다. 깨졌으면 다시 만든다
            if ($cached !== false && substr($cached, 0, 3) === "\xFF\xD8\xFF" && substr($cached, -2) === "\xFF\xD9") {
                return $cached;
            }
            $jpeg = $this->encodeJpeg($source);
            if ($lock !== false) $this->cacheJpeg($jpeg, $cache);
            return $jpeg;
        } finally {
            if ($lock !== false) $this->releaseStorageLock($lock);
        }
    }

    private function cacheJpeg(string $jpeg, string $destination): void
    {
        $temporary = $this->staging . DIRECTORY_SEPARATOR . bin2hex(random_bytes(32));
        $stored = @file_put_contents($temporary, $jpeg) === strlen($jpeg);
        if ($stored) {
            @chmod($temporary, 0600);
            $stored = @rename($temporary, $destination);
        }
        if (!$stored) {
            if (is_file($temporary)) @unlink($temporary);
            error_log('JPEG copy could not be cached');
        }
    }

    private function encodeJpeg(string $source): string
    {
        $info = @getimagesize($source);
        if ($info === false || $info[0] < 1 || $info[1] < 1) throw new ContentJpegException('Unreadable image.');
        [$width, $height] = $info;
        // 이미 알맞은 JPEG(RGB)면 다시 압축하지 않는다
        if ($info[2] === IMAGETYPE_JPEG && ($info['channels'] ?? 0) === 3 && filesize($source) <= self::JPEG_MAX_BYTES) {
            $original = @file_get_contents($source);
            if ($original === false) throw new ContentJpegException('Unreadable image.');
            return $original;
        }
        if ($width * $height > self::JPEG_MAX_PIXELS) throw new ContentJpegException('Image has too many pixels.');
        $decoder = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'][$info[2]] ?? null;
        if ($decoder === null || !function_exists($decoder) || !function_exists('imagejpeg')) {
            throw new ContentJpegException('Image conversion is unavailable.');
        }
        $image = @$decoder($source);
        if ($image === false) throw new ContentJpegException('Image could not be decoded.');
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) throw new ContentJpegException('Canvas could not be created.');
        // JPEG에는 투명이 없으므로 흰 바탕에 합친다. 프로필이 없는 JPEG는 sRGB로 읽힌다
        imagefilledrectangle($canvas, 0, 0, $width, $height, imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        $copied = imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);
        imagedestroy($image);
        ob_start();
        $encoded = $copied && @imagejpeg($canvas, null, self::JPEG_QUALITY);
        $jpeg = (string)ob_get_clean();
        imagedestroy($canvas);
        if (!$encoded || $jpeg === '' || strlen($jpeg) > self::JPEG_MAX_BYTES) {
            throw new ContentJpegException('Image could not be encoded.');
        }
        return $jpeg;
    }

    private function acquireStorageLock(string $storageName)
    {
        $path = $this->staging . DIRECTORY_SEPARATOR . hash('sha256', 'lock:' . $storageName) . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) return false;
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            return false;
        }
        return $handle;
    }

    private function releaseStorageLock($handle): void
    {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    private function variantStorageName(string $storageName, int $width): string
    {
        return hash('sha256', $storageName . ':w' . $width);
    }

    private function writeResizedWebp($image, int $sourceWidth, int $sourceHeight, int $width, int $height, string $path): void
    {
        $output = imagecreatetruecolor($width, $height);
        if ($output === false) throw new ContentUploadException('Cover image could not be resized.');
        try {
            imagealphablending($output, false);
            imagesavealpha($output, true);
            $transparent = imagecolorallocatealpha($output, 0, 0, 0, 127);
            imagefilledrectangle($output, 0, 0, $width, $height, $transparent);
            if (!imagecopyresampled($output, $image, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight)) {
                throw new ContentUploadException('Cover image could not be resized.');
            }
            if (!@imagewebp($output, $path, 82)) {
                throw new ContentUploadException('Cover image could not be encoded.');
            }
            @chmod($path, 0600);
        } finally {
            imagedestroy($output);
        }
    }

    private function assertUpload(array $upload, int $maxBytes): void
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ContentUploadException('Upload did not complete.');
        }
        $source = (string)($upload['tmp_name'] ?? '');
        $size = (int)($upload['size'] ?? -1);
        if ($source === '' || !is_file($source) || $size < 1 || $size > $maxBytes || filesize($source) !== $size) {
            throw new ContentUploadException('Upload size is invalid.');
        }
    }

    private function decodeImage(string $path, string $mime)
    {
        if ($mime === 'image/jpeg') {
            return @imagecreatefromjpeg($path);
        }
        if ($mime === 'image/png') {
            return @imagecreatefrompng($path);
        }
        return @imagecreatefromwebp($path);
    }

    private function orientJpeg($image, string $path)
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $orientation = (int)($exif['Orientation'] ?? 1);
        $rotated = false;
        if ($orientation === 3) {
            $rotated = imagerotate($image, 180, 0);
        } elseif ($orientation === 6) {
            $rotated = imagerotate($image, -90, 0);
        } elseif ($orientation === 8) {
            $rotated = imagerotate($image, 90, 0);
        }
        if ($rotated !== false) {
            imagedestroy($image);
            return $rotated;
        }
        return $image;
    }

    private function inspectZip(string $path, string $extension): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new ContentUploadException('Invalid ZIP archive.');
        }
        try {
            if ($zip->numFiles > 1000) {
                throw new ContentUploadException('ZIP archive has too many entries.');
            }
            $expanded = 0;
            $familyFound = $extension === 'zip';
            $familyPrefix = ['docx'=>'word/', 'xlsx'=>'xl/', 'pptx'=>'pptx/', 'hwpx'=>'Contents/content.hpf'][$extension] ?? null;
            if ($extension === 'pptx') {
                $familyPrefix = 'ppt/';
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat)) {
                    throw new ContentUploadException('ZIP entry is unreadable.');
                }
                $name = (string)$stat['name'];
                if ($name === '' || strpos($name, "\0") !== false || preg_match('#^(?:/|\\\\|[A-Za-z]:)#', $name)) {
                    throw new ContentUploadException('ZIP entry path is unsafe.');
                }
                $segments = preg_split('#[\\\\/]#', $name);
                if (in_array('..', $segments ?: [], true)) {
                    throw new ContentUploadException('ZIP entry path is unsafe.');
                }
                $expanded += (int)($stat['size'] ?? 0);
                if ($expanded > 200 * 1024 * 1024) {
                    throw new ContentUploadException('ZIP archive expands beyond the allowed size.');
                }
                $entryExtension = strtolower(pathinfo(rtrim($name, '/'), PATHINFO_EXTENSION));
                if (in_array($entryExtension, ['php','phtml','phar','html','htm','svg','js','exe','dll','sh','bat'], true)) {
                    throw new ContentUploadException('ZIP archive contains an unsafe file type.');
                }
                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
                    $mode = ($attributes >> 16) & 0170000;
                    if ($mode === 0120000) {
                        throw new ContentUploadException('ZIP archive contains a symbolic link.');
                    }
                }
                if ($familyPrefix !== null && ($name === $familyPrefix || strpos($name, $familyPrefix) === 0)) {
                    $familyFound = true;
                }
            }
            if (!$familyFound) {
                throw new ContentUploadException('ZIP document family marker is missing.');
            }
        } finally {
            $zip->close();
        }
    }

    private function safeOriginalName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[[:cntrl:]\\\\\/]+/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $name = mb_substr($name, 0, 255, 'UTF-8');
        return $name !== '' ? $name : 'download';
    }
}
