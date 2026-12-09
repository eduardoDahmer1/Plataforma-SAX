<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class ImageConverterService
{
    // Lado máximo (px) permitido antes de reduzir proporcionalmente — evita fotos de celular
    // (4000x3000+) gerarem WebPs pesados mesmo sem nenhum limite de tamanho de arquivo na validação.
    private const MAX_DIMENSION = 2000;

    /**
     * Convierte una imagen subida a WebP y la guarda en el disco público.
     * Si la imagen es muy grande (en dimensiones), se reduce proporcionalmente antes de
     * codificar — así no hace falta rechazar el archivo por tamaño, siempre se acepta.
     *
     * @param  UploadedFile  $image      Archivo subido.
     * @param  string        $directory  Carpeta destino ya resuelta (ej: 'brands/logo').
     * @param  array         $options    ['quality' => int (0-100, default 80),
     *                                    'strict'  => bool (default true),
     *                                    'max_dimension' => int (default 2000),
     *                                    'width' => int|null,
     *                                    'height' => int|null,
     *                                    'fit' => 'contain'|'cover' (default contain),
     *                                    'filename' => string (nome opcional, sempre .webp)]
     * @return string|null   Ruta relativa dentro del disco 'public', o null si strict=false y falla.
     *
     * @throws \Exception  Cuando strict=true y el formato no se puede procesar.
     */
    public function toWebp(UploadedFile $image, string $directory, array $options = []): ?string
    {
        $quality = $options['quality'] ?? 80;
        $strict  = $options['strict'] ?? true;
        $maxDimension = max((int) ($options['max_dimension'] ?? self::MAX_DIMENSION), 64);
        $targetWidth = isset($options['width']) ? max((int) $options['width'], 64) : null;
        $targetHeight = isset($options['height']) ? max((int) $options['height'], 64) : null;
        $cover = ($options['fit'] ?? 'contain') === 'cover' && $targetWidth && $targetHeight;

        ini_set('memory_limit', '512M');

        $directory = trim($directory, '/');
        $extension = strtolower($image->getClientOriginalExtension());
        $requestedFilename = $options['filename'] ?? null;
        $filename = $requestedFilename
            ? pathinfo(basename($requestedFilename), PATHINFO_FILENAME) . '.webp'
            : uniqid() . '.webp';
        $relativePath = $directory . '/' . $filename;
        $disk = Storage::disk('public');

        if (!$disk->exists($directory) && !$disk->makeDirectory($directory)) {
            throw new \RuntimeException('Não foi possível preparar a pasta de destino da imagem.');
        }

        $fullPath = $disk->path($relativePath);

        // Imagick cobre AVIF/HEIC/TIFF e outros formatos que o GD deste servidor
        // não decodifica. O resultado administrativo continua sendo sempre WebP.
        if (extension_loaded('imagick')) {
            try {
                $imagick = new \Imagick($image->getRealPath());
                $imagick->setIteratorIndex(0);
                if (method_exists($imagick, 'autoOrientImage')) {
                    $imagick->autoOrientImage();
                }
                $imagick->setImageFormat('webp');
                $imagick->setImageCompressionQuality($quality);
                $imagick->stripImage();

                if ($cover) {
                    $this->cropImagickToDimensions($imagick, $targetWidth, $targetHeight);
                } else {
                    $width = $imagick->getImageWidth();
                    $height = $imagick->getImageHeight();
                    if ($width > $maxDimension || $height > $maxDimension) {
                        // Best fit preserva a proporção; fill=true adicionaria faixas
                        // até completar um quadro quadrado, inclusive nos banners.
                        $imagick->thumbnailImage($maxDimension, $maxDimension, true, false);
                    }
                }

                $imagick->writeImage($fullPath);
                $imagick->clear();
                $imagick->destroy();

                return $relativePath;
            } catch (\Throwable $exception) {
                // O GD ainda pode processar formatos comuns caso o codec do Imagick falhe.
            }
        }

        $tempPath      = $image->getRealPath();
        $imageResource = match ($extension) {
            'jpeg', 'jpg', 'jfif' => @imagecreatefromjpeg($tempPath),
            'png'                 => @imagecreatefrompng($tempPath),
            'gif'                 => @imagecreatefromgif($tempPath),
            'bmp'                 => @imagecreatefrombmp($tempPath),
            'tga'                 => @imagecreatefromtga($tempPath),
            'webp'                => @imagecreatefromwebp($tempPath),
            default               => @imagecreatefromstring(file_get_contents($tempPath)),
        };

        // No se pudo crear el recurso de imagen.
        if (!$imageResource) {
            if ($strict) {
                throw new \Exception('Formato de imagem não suportado ou arquivo inválido.');
            }

            // Nunca salve uma imagem administrativa fora de WebP silenciosamente.
            return null;
        }

        // Preserva transparencia (PNG con canal alfa).
        imagepalettetotruecolor($imageResource);
        imagealphablending($imageResource, true);
        imagesavealpha($imageResource, true);

        $imageResource = $cover
            ? $this->cropToDimensions($imageResource, $targetWidth, $targetHeight)
            : $this->resizeIfTooLarge($imageResource, $maxDimension);

        if (! imagewebp($imageResource, $fullPath, $quality)) {
            imagedestroy($imageResource);
            throw new \Exception('Não foi possível converter a imagem para WebP.');
        }
        imagedestroy($imageResource);

        return $relativePath;
    }

    /** Recorta pelo centro, com o mesmo comportamento visual do modo "Preencher" do editor. */
    private function cropImagickToDimensions(\Imagick $image, int $targetWidth, int $targetHeight): void
    {
        $scale = max($targetWidth / $image->getImageWidth(), $targetHeight / $image->getImageHeight());
        $resizedWidth = max((int) ceil($image->getImageWidth() * $scale), $targetWidth);
        $resizedHeight = max((int) ceil($image->getImageHeight() * $scale), $targetHeight);

        $image->resizeImage($resizedWidth, $resizedHeight, \Imagick::FILTER_LANCZOS, 1);
        $image->cropImage(
            $targetWidth,
            $targetHeight,
            max((int) floor(($resizedWidth - $targetWidth) / 2), 0),
            max((int) floor(($resizedHeight - $targetHeight) / 2), 0)
        );
        $image->setImagePage(0, 0, 0, 0);
    }

    /** Recorta pelo centro e redimensiona diretamente para o quadro de destino. */
    private function cropToDimensions($imageResource, int $targetWidth, int $targetHeight)
    {
        $width = imagesx($imageResource);
        $height = imagesy($imageResource);
        $sourceRatio = $width / $height;
        $targetRatio = $targetWidth / $targetHeight;

        if ($sourceRatio > $targetRatio) {
            $sourceHeight = $height;
            $sourceWidth = (int) round($height * $targetRatio);
            $sourceX = (int) floor(($width - $sourceWidth) / 2);
            $sourceY = 0;
        } else {
            $sourceWidth = $width;
            $sourceHeight = (int) round($width / $targetRatio);
            $sourceX = 0;
            $sourceY = (int) floor(($height - $sourceHeight) / 2);
        }

        $cropped = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);
        imagecopyresampled(
            $cropped,
            $imageResource,
            0,
            0,
            $sourceX,
            $sourceY,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        );
        imagedestroy($imageResource);

        return $cropped;
    }

    // Reduz proporcionalmente se largura ou altura passarem de $maxDimension; senão devolve intacto.
    private function resizeIfTooLarge($imageResource, int $maxDimension)
    {
        $width = imagesx($imageResource);
        $height = imagesy($imageResource);

        if ($width <= $maxDimension && $height <= $maxDimension) {
            return $imageResource;
        }

        $ratio = min($maxDimension / $width, $maxDimension / $height);
        $newWidth = max((int) round($width * $ratio), 1);
        $newHeight = max((int) round($height * $ratio), 1);

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $imageResource, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($imageResource);

        return $resized;
    }
}
