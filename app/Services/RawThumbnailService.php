<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Service for generating thumbnails from RAW image files.
 * 
 * Extracts embedded JPEG previews from RAW files (NEF, CR2, ARW, DNG, etc.)
 * This happens at UPLOAD TIME, not lazily from the UI.
 * 
 * IMPORTANT: Only saves thumbnail_path if extraction SUCCEEDS.
 * Never generates placeholder images.
 */
class RawThumbnailService
{
    /**
     * Minimum file size for a valid thumbnail (10KB)
     * Anything smaller is likely junk or empty
     */
    protected const MIN_THUMBNAIL_SIZE = 10000;

    /**
     * RAW file extensions we support
     */
    protected array $rawExtensions = [
        'nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'raf', 'rw2', 'pef', 'srw', 'x3f', '3fr', 'fff', 'iiq', 'rwl'
    ];

    /**
     * Check if a filename is a RAW image
     */
    public function isRawFile(string $filename): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($extension, $this->rawExtensions);
    }

    /**
     * Determine whether a RAW file uses a compression variant that Autoenhance
     * cannot decode and therefore must be substituted with a JPEG before upload.
     *
     * Per Autoenhance's published format guidelines, the unsupported variants are:
     *  - Nikon High Efficiency (HE / HE*) — newer Z-series bodies (Z9, Z8, Zf,
     *    Z6 III, Z5 II, ...). These come back as partially-decoded / corrupted images.
     *  - Canon CRAW (lossy CR3).
     *  - Sony lossless-compressed ARW (processes with a visible border).
     *
     * Detection relies on ExifTool. If ExifTool is unavailable we conservatively
     * return false (treat as supported) so we never block an otherwise-valid upload.
     */
    public function autoenhanceNeedsJpegSubstitution(string $sourcePath): bool
    {
        if (!file_exists($sourcePath) || !$this->commandExists('exiftool')) {
            return false;
        }

        $cmd = sprintf(
            'exiftool -s3 -NEFCompression -Compression -CompressorVersion -FileType %s 2>&1',
            escapeshellarg($sourcePath)
        );
        $output = [];
        $code = $this->runCommand($cmd, $output);
        if ($code !== 0) {
            return false;
        }

        $text = strtolower(implode("\n", $output));

        // Nikon High Efficiency (HE / HE*).
        if (str_contains($text, 'high efficiency')) {
            return true;
        }
        // Canon CRAW (lossy CR3).
        if (str_contains($text, 'craw')) {
            return true;
        }
        // Sony lossless-compressed ARW.
        if (str_contains($text, 'lossless')) {
            return true;
        }

        return false;
    }

    /**
     * Extract a FULL-SIZE JPEG from a RAW file for upload to Autoenhance.
     *
     * Unlike generateThumbnail(), this does NOT downscale — the goal is the
     * highest-quality standalone JPEG we can produce. Prefers the embedded
     * full-size JPEG (JpgFromRaw, then PreviewImage) via ExifTool, then falls
     * back to a full-resolution ImageMagick conversion.
     *
     * Returns an absolute path to a temporary JPEG file (caller must delete it),
     * or null if extraction failed.
     */
    public function extractFullSizeJpeg(string $sourcePath): ?string
    {
        if (!file_exists($sourcePath)) {
            return null;
        }

        $output = tempnam(sys_get_temp_dir(), 'ae_jpg_');
        if ($output === false) {
            return null;
        }

        // 1. ExifTool embedded JPEG (full-size first, then medium preview).
        if ($this->commandExists('exiftool')) {
            foreach (['JpgFromRaw', 'PreviewImage'] as $tag) {
                $jpegData = $this->extractEmbeddedJpegData($sourcePath, $tag);

                if ($jpegData && strlen($jpegData) >= self::MIN_THUMBNAIL_SIZE) {
                    file_put_contents($output, $jpegData);
                    clearstatcache(true, $output);
                    if ($this->isValidThumbnail($output) && (@getimagesize($output)[2] ?? null) === IMAGETYPE_JPEG) {
                        Log::info('RawThumbnailService: Extracted full-size JPEG via exiftool', [
                            'source' => basename($sourcePath),
                            'tag' => $tag,
                            'bytes' => strlen($jpegData),
                        ]);
                        return $output;
                    }
                }
            }
        }

        // 2. Full-resolution ImageMagick conversion (no downscale).
        if ($this->commandExists('magick') || $this->isRealImageMagickConvert()) {
            $convertCmd = $this->commandExists('magick') ? 'magick' : 'convert';
            $cmd = sprintf(
                '%s %s -quality 92 %s',
                $convertCmd,
                escapeshellarg($sourcePath . '[0]'),
                escapeshellarg('jpeg:'.$output)
            );
            exec($cmd, $out, $code);
            clearstatcache(true, $output);
            if ($code === 0 && $this->isValidThumbnail($output) && (@getimagesize($output)[2] ?? null) === IMAGETYPE_JPEG) {
                Log::info('RawThumbnailService: Extracted full-size JPEG via ImageMagick', [
                    'source' => basename($sourcePath),
                ]);
                return $output;
            }
        }

        if (file_exists($output)) {
            unlink($output);
        }
        return null;
    }

    /**
     * Generate thumbnail for a RAW file.
     * Returns the relative path to the thumbnail, or null if failed.
     * 
     * IMPORTANT: Returns NULL if extraction fails. Does NOT generate placeholders.
     * 
     * @param string $sourcePath Absolute path to the RAW file
     * @param string $thumbnailDir Directory to store thumbnail (relative to storage/app/public)
     * @param string|null $thumbnailName Optional custom name for thumbnail
     * @return string|null Relative path to thumbnail (for storage in DB), or null if failed
     */
    public function generateThumbnail(string $sourcePath, string $thumbnailDir, ?string $thumbnailName = null): ?string
    {
        if (!file_exists($sourcePath)) {
            Log::warning('RawThumbnailService: Source file not found', ['path' => $sourcePath]);
            return null;
        }

        $filename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $thumbnailName = $thumbnailName ?? $filename . '_thumb.jpg';
        $thumbnailRelativePath = $thumbnailDir . '/' . $thumbnailName;
        $thumbnailAbsPath = storage_path('app/public/' . $thumbnailRelativePath);

        // Ensure directory exists
        $dir = dirname($thumbnailAbsPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Clean up any previous failed attempt
        if (file_exists($thumbnailAbsPath)) {
            unlink($thumbnailAbsPath);
        }

        // Try extraction methods in order of preference
        // 1. ExifTool (fastest, extracts embedded JPEG)
        // 2. ffmpeg (useful for ISO-BMFF/CR3 embedded video/image tracks)
        // 3. dcraw demosaic (slower, but works when no embedded preview exists)
        // 4. ImageMagick (slowest, full conversion)
        
        $success = $this->extractWithExiftool($sourcePath, $thumbnailAbsPath)
            || $this->extractWithFfmpeg($sourcePath, $thumbnailAbsPath)
            || $this->extractWithDcrawDemosaic($sourcePath, $thumbnailAbsPath)
            || $this->extractWithImageMagick($sourcePath, $thumbnailAbsPath);

        // Validate the result - must be a real image, not junk
        if ($success && $this->isValidThumbnail($thumbnailAbsPath)) {
            Log::info('RawThumbnailService: Thumbnail generated successfully', [
                'source' => basename($sourcePath),
                'thumbnail' => $thumbnailRelativePath,
                'size' => filesize($thumbnailAbsPath),
            ]);
            return $thumbnailRelativePath;
        }

        // Clean up failed attempt
        if (file_exists($thumbnailAbsPath)) {
            unlink($thumbnailAbsPath);
        }

        Log::warning('RawThumbnailService: All extraction methods failed', [
            'source' => $sourcePath,
            'exiftool_available' => $this->commandExists('exiftool'),
            'ffmpeg_available' => $this->commandExists('ffmpeg'),
            'dcraw_available' => $this->commandExists('dcraw'),
            'magick_available' => $this->commandExists('magick') || $this->commandExists('convert'),
        ]);
        
        // Return NULL - do NOT generate a placeholder
        return null;
    }

    /**
     * Validate that a thumbnail file is a real image
     */
    protected function isValidThumbnail(string $path): bool
    {
        if (!file_exists($path)) {
            return false;
        }

        $size = filesize($path);
        if ($size < self::MIN_THUMBNAIL_SIZE) {
            Log::debug('RawThumbnailService: Thumbnail too small, likely junk', [
                'path' => $path,
                'size' => $size,
                'min_required' => self::MIN_THUMBNAIL_SIZE,
            ]);
            return false;
        }

        // Verify it's actually a JPEG
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $path);
        finfo_close($finfo);

        if (!in_array($mimeType, ['image/jpeg', 'image/jpg', 'image/png'])) {
            Log::debug('RawThumbnailService: Invalid MIME type', [
                'path' => $path,
                'mime' => $mimeType,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Extract embedded JPEG using exiftool
     * 
     * Tries in order: JpgFromRaw (best), PreviewImage, ThumbnailImage
     */
    protected function extractWithExiftool(string $source, string $output): bool
    {
        if (!$this->commandExists('exiftool')) {
            Log::debug('RawThumbnailService: exiftool not available');
            return false;
        }

        // CORRECT ORDER: JpgFromRaw first (full-size embedded JPEG)
        $tags = ['JpgFromRaw', 'PreviewImage', 'OtherImage', 'ThumbnailImage'];

        foreach ($tags as $tag) {
            // Windows-compatible command (no 2>/dev/null)
            $cmd = sprintf(
                'exiftool -b -%s %s',
                $tag,
                escapeshellarg($source)
            );
            
            $descriptorspec = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            
            $process = proc_open($cmd, $descriptorspec, $pipes);
            
            if (is_resource($process)) {
                $jpegData = stream_get_contents($pipes[1]);
                fclose($pipes[0]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                
                // Check if we got valid data
                if ($jpegData && strlen($jpegData) >= self::MIN_THUMBNAIL_SIZE) {
                    file_put_contents($output, $jpegData);
                    
                    if ($this->isValidThumbnail($output)) {
                        Log::info("RawThumbnailService: Extracted using exiftool -{$tag}", [
                            'source' => basename($source),
                            'size' => strlen($jpegData),
                        ]);
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Extract the first decodable CR3/RAW preview frame through ffmpeg. */
    protected function extractWithFfmpeg(string $source, string $output): bool
    {
        if (! $this->commandExists('ffmpeg')) {
            return false;
        }

        $cmd = sprintf(
            'ffmpeg -y -loglevel error -i %s -frames:v 1 -vf %s -q:v 3 %s 2>&1',
            escapeshellarg($source),
            escapeshellarg('scale=800:800:force_original_aspect_ratio=decrease'),
            escapeshellarg($output)
        );
        $outputLines = [];
        $code = $this->runCommand($cmd, $outputLines);

        if ($code === 0 && $this->isValidThumbnail($output)) {
            Log::info('RawThumbnailService: Extracted using ffmpeg', [
                'source' => basename($source),
            ]);
            return true;
        }

        if (file_exists($output)) {
            @unlink($output);
        }

        return false;
    }

    /**
     * Use dcraw to demosaic the RAW file (slower, but works when no embedded preview)
     * Creates a half-size PPM, then converts to JPEG
     */
    protected function extractWithDcrawDemosaic(string $source, string $output): bool
    {
        if (!$this->commandExists('dcraw')) {
            Log::debug('RawThumbnailService: dcraw not available');
            return false;
        }

        // Send dcraw output to NVMe instead of creating sidecars beside an
        // original, which can now live on the HDD or a read-only source.
        $thumbCmd = sprintf(
            'dcraw -e -c %s > %s',
            escapeshellarg($source),
            escapeshellarg($output)
        );
        exec($thumbCmd, $out, $code);
        if ($code === 0 && $this->isValidThumbnail($output)) {
            Log::info('RawThumbnailService: Extracted using dcraw -e', [
                'source' => basename($source),
            ]);
            return true;
        }
        if (is_file($output)) {
            unlink($output);
        }
        $ppmPath = tempnam(sys_get_temp_dir(), 'raw-demosaic-');
        if ($ppmPath === false) {
            return false;
        }

        // Second try: Full demosaic (slower, but guaranteed to work)
        // -w = use camera white balance
        // -h = half-size (faster, good enough for thumbnails)
        // -q 0 = fast interpolation
        $demosaicCmd = sprintf(
            'dcraw -w -h -q 0 -c %s > %s',
            escapeshellarg($source),
            escapeshellarg($ppmPath)
        );
        try {
            exec($demosaicCmd, $out, $code);
            if ($code !== 0 || !is_file($ppmPath) || filesize($ppmPath) === 0) {
                return false;
            }
            $converted = $this->convertPpmToJpeg($ppmPath, $output);
            return $converted && $this->isValidThumbnail($output);
        } finally {
            if (is_file($ppmPath)) {
                unlink($ppmPath);
            }
        }
    }

    /**
     * Convert PPM to JPEG
     */
    protected function convertPpmToJpeg(string $ppmPath, string $jpegPath): bool
    {
        // Try ImageMagick first
        if ($this->commandExists('magick') || $this->isRealImageMagickConvert()) {
            $convertCmd = $this->commandExists('magick') ? 'magick' : 'convert';
            $cmd = sprintf(
                '%s %s -resize 800x800 -quality 85 %s',
                $convertCmd,
                escapeshellarg($ppmPath),
                escapeshellarg($jpegPath)
            );
            exec($cmd, $out, $code);
            
            if ($code === 0 && file_exists($jpegPath)) {
                return true;
            }
        }

        // Fallback to PHP GD
        if (function_exists('imagecreatefrompnm') || function_exists('imagecreatefromstring')) {
            $imageData = file_get_contents($ppmPath);
            $image = @imagecreatefromstring($imageData);
            
            if ($image) {
                // Resize to max 800px
                $width = imagesx($image);
                $height = imagesy($image);
                $maxDim = 800;
                
                if ($width > $maxDim || $height > $maxDim) {
                    $ratio = min($maxDim / $width, $maxDim / $height);
                    $newWidth = (int)($width * $ratio);
                    $newHeight = (int)($height * $ratio);
                    
                    $resized = imagecreatetruecolor($newWidth, $newHeight);
                    imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                    imagedestroy($image);
                    $image = $resized;
                }
                
                imagejpeg($image, $jpegPath, 85);
                imagedestroy($image);
                
                return file_exists($jpegPath);
            }
        }

        return false;
    }

    /**
     * Convert using ImageMagick directly (slowest, but most compatible)
     */
    protected function extractWithImageMagick(string $source, string $output): bool
    {
        if (!$this->commandExists('magick') && !$this->isRealImageMagickConvert()) {
            Log::debug('RawThumbnailService: ImageMagick not available');
            return false;
        }

        $convertCmd = $this->commandExists('magick') ? 'magick' : 'convert';

        // Try to extract preview layer first (fast)
        $cmd = sprintf(
            '%s %s -thumbnail 800x800 -quality 85 %s',
            $convertCmd,
            escapeshellarg($source . '[0]'), // [0] gets first layer/preview
            escapeshellarg($output)
        );
        exec($cmd, $out, $code);

        if ($code === 0 && $this->isValidThumbnail($output)) {
            Log::info('RawThumbnailService: Converted using ImageMagick', [
                'source' => basename($source),
            ]);
            return true;
        }

        return false;
    }

    /**
     * Check if a command exists on the system
     */
    protected function commandExists(string $command): bool
    {
        $check = PHP_OS_FAMILY === 'Windows' ? 'where' : 'which';
        exec("$check $command 2>&1", $output, $code);
        return $code === 0;
    }

    /**
     * Execute a metadata command. Kept behind a seam so unit tests never need
     * to inspect arbitrary files from a developer's storage directory.
     *
     * @param array<int, string> $output
     */
    protected function runCommand(string $command, array &$output): int
    {
        exec($command, $output, $code);

        return $code;
    }

    /**
     * Read an embedded JPEG from a RAW file without exposing process resources
     * to the higher-level selection and validation logic.
     */
    protected function extractEmbeddedJpegData(string $sourcePath, string $tag): ?string
    {
        $command = sprintf('exiftool -b -%s %s', $tag, escapeshellarg($sourcePath));
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes);
        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $jpegData = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return $exitCode === 0 && is_string($jpegData) && $jpegData !== ''
            ? $jpegData
            : null;
    }

    /**
     * Determine whether `convert` resolves to ImageMagick rather than a
     * different tool of the same name.
     *
     * On Windows, `where convert` matches C:\Windows\System32\convert.exe (the
     * NTFS file-system conversion utility), which is NOT ImageMagick. Treating
     * that as ImageMagick causes silent failures, so we verify the binary is
     * actually ImageMagick before relying on it.
     */
    protected function isRealImageMagickConvert(): bool
    {
        if (!$this->commandExists('convert')) {
            return false;
        }

        // `convert -version` prints "Version: ImageMagick ..." for the real tool.
        // The Windows NTFS convert.exe ignores -version and prints usage text.
        exec('convert -version 2>&1', $output, $code);
        $text = strtolower(implode("\n", (array) $output));

        return str_contains($text, 'imagemagick');
    }

    /**
     * Get list of supported RAW extensions
     */
    public function getSupportedExtensions(): array
    {
        return $this->rawExtensions;
    }

    /**
     * Debug: Check what preview tags exist in a RAW file
     */
    public function getAvailablePreviews(string $sourcePath): array
    {
        if (!$this->commandExists('exiftool') || !file_exists($sourcePath)) {
            return [];
        }

        $cmd = sprintf(
            'exiftool -a -G1 -s %s 2>&1',
            escapeshellarg($sourcePath)
        );
        $output = [];
        exec($cmd, $output, $code);

        $previews = [];
        foreach ($output as $line) {
            if (stripos($line, 'jpg') !== false || stripos($line, 'preview') !== false || stripos($line, 'thumbnail') !== false) {
                $previews[] = trim($line);
            }
        }

        return $previews;
    }
}
