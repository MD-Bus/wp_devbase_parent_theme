<?php

namespace ASENHA\Classes;

use Imagick;
/**
 * Class for Image Upload Control module
 *
 * @since 6.9.5
 */
class Image_Upload_Control {
    /**
     * Maximum pixel count allowed for pixel-level PNG transparency inspection
     * when the PNG header cannot prove opacity on its own.
     *
     * Images exceeding this threshold fail closed to transparent (not converted
     * to JPEG) to prevent CPU/memory DoS from crafted high-dimension PNGs.
     *
     * @since 9.5.2
     *
     * @var int
     */
    const MAX_TRANSPARENCY_SCAN_PIXELS = 25000000;

    /**
     * Maximum pixel count allowed when decoding an uploaded raster image into
     * memory for format conversion.
     *
     * Prevents decompression-bomb uploads from exhausting PHP memory.
     *
     * @since 9.5.2
     *
     * @var int
     */
    const MAX_DECODE_PIXELS = 25000000;

    public $png_is_transparent;

    /**
     * Per-request cache of PNG transparency checks, keyed by file path.
     *
     * @since 9.1.2
     *
     * @var array
     */
    private $png_transparency_cache;

    /**
     * Last readable PNG path seen by `image_editor_output_format` in this request.
     *
     * WordPress calls the filter with the source path first, then again with
     * an empty or not-yet-written destination when generating intermediate sizes.
     *
     * @since 9.1.2
     *
     * @var string
     */
    private $png_source_file;

    /**
     * Last non-empty path seen by `image_editor_output_format` in this request.
     *
     * Core passes a null file name when it saves sub-sizes, so the '-nr'
     * exclusion is checked against the image the sizes are made from.
     *
     * @since 9.5.3
     *
     * @var string
     */
    private $output_format_source;

    /**
     * Array storing the file names that were processed, as keys.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L30
     *
     * @access private
     *
     * @var array
     */
    private $orientation_fixed;

    /**
     * Array storing the meta data of original files in case it
     * needs to be restored later.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L42
     *
     * @access private
     *
     * @var array
     */
    private $previous_meta;

    /**
     * Constructor
     * @since 7.4.3
     */
    function __construct() {
        $this->png_is_transparent = false;
        $this->png_transparency_cache = array();
        $this->png_source_file = '';
        $this->output_format_source = '';
        $this->orientation_fixed = array();
        $this->previous_meta = array();
    }

    /**
     * Handler for image uploads. Convert and resize images.
     *
     * @since 4.3.0
     */
    public function image_upload_handler( $upload ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( $this->is_client_side_processing_enabled( $options ) && $this->is_client_side_upload_request() ) {
            $disable_image_conversion = false;
            // wasm-vips does not handle BMP; keep server-side conversion on the original upload.
            if ( !$disable_image_conversion && isset( $upload['type'], $upload['file'] ) && ('image/bmp' === $upload['type'] || 'image/x-ms-bmp' === $upload['type']) && false === strpos( $upload['file'], '-nr.' ) ) {
                return $this->maybe_convert_image( 'bmp', $upload );
            }
            return $upload;
        }
        $applicable_mime_types = array(
            'image/bmp',
            'image/x-ms-bmp',
            'image/png',
            'image/jpeg',
            'image/jpg',
            'image/webp'
        );
        $disable_image_conversion = false;
        if ( in_array( $upload['type'], $applicable_mime_types ) ) {
            // Exlude from conversion and resizing images with filenames ending with '-nr', e.g. birds-nr.png
            if ( false !== strpos( $upload['file'], '-nr.' ) ) {
                return $upload;
            }
            // Image conversion is not disabled
            if ( !$disable_image_conversion ) {
                // Convert BMP
                if ( 'image/bmp' === $upload['type'] || 'image/x-ms-bmp' === $upload['type'] ) {
                    $upload = $this->maybe_convert_image( 'bmp', $upload );
                }
                // Convert PNG without transparency
                if ( 'image/png' === $upload['type'] ) {
                    $upload = $this->maybe_convert_image( 'png', $upload );
                }
            }
            // At this point, BMPs and non-transparent PNGs are already converted to JPGs, unless excluded with '-nr' suffix.
            // Let's perform resize operation as needed, i.e. if image dimension is larger than specified
            $mime_types_to_resize = array(
                'image/jpeg',
                'image/jpg',
                'image/png',
                'image/webp'
            );
            if ( !is_wp_error( $upload ) && in_array( $upload['type'], $mime_types_to_resize ) && filesize( $upload['file'] ) > 0 ) {
                // https://developer.wordpress.org/reference/classes/wp_image_editor/
                $wp_image_editor = wp_get_image_editor( $upload['file'] );
                if ( !is_wp_error( $wp_image_editor ) ) {
                    $image_size = $wp_image_editor->get_size();
                    $max_width = $options['image_max_width'];
                    $max_height = $options['image_max_height'];
                    $convert_to_jpg_quality = 82;
                    $did_resize = false;
                    // Check upload image's dimension and only resize if larger than the defined max dimension
                    if ( isset( $image_size['width'] ) && $image_size['width'] > $max_width || isset( $image_size['height'] ) && $image_size['height'] > $max_height ) {
                        $wp_image_editor->resize( $max_width, $max_height, false );
                        // false is for no cropping
                        $did_resize = true;
                    }
                    // Save only when a resize happened.
                    // Avoid re-encoding (and potentially recompressing) images that are already within max dimensions.
                    if ( $did_resize ) {
                        if ( 'image/jpg' === $upload['type'] || 'image/jpeg' === $upload['type'] ) {
                            $wp_image_editor->set_quality( $convert_to_jpg_quality );
                        }
                        // Overwrite the upload in its own format. ASE's output format map (for
                        // client-side processing) would otherwise make WP_Image_Editor write
                        // x.webp next to an unresized x.jpg. Conversion happens further below.
                        add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
                        $wp_image_editor->save( $upload['file'] );
                        remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
                    }
                }
            }
        }
        return $upload;
    }

    /**
     * Convert BMP or PNG without transparency into JPG
     *
     * @since 4.3.0
     */
    public function maybe_convert_image( $file_extension, $upload ) {
        $image_object = false;
        $reusable_image = null;
        // Get image object from uploaded BMP/PNG. imagecreatefromstring() accepts
        // any raster type GD supports, so a valid image with a mismatched
        // extension (common in demo imports) is still converted.
        if ( 'png' === $file_extension ) {
            $this->png_is_transparent = $this->png_has_transparency( $upload['file'], $reusable_image, true );
            // Do not convert PNG with alpha/transparency, or a file that could not be decoded.
            if ( $this->png_is_transparent ) {
                return $upload;
            }
        }
        $reusable_imagick = ( $reusable_image instanceof Imagick ? $reusable_image : null );
        if ( is_gd_image( $reusable_image ) ) {
            // Reuse the GD image decoded during transparency inspection to avoid double-decoding.
            $image_object = $reusable_image;
        } elseif ( null === $reusable_imagick && ('bmp' === $file_extension || 'png' === $file_extension) ) {
            $image_object = $this->load_gd_image_from_file( $upload['file'] );
        }
        // Let's convert BMP and non-transparent PNG into JPG
        $converted_to_jpg = false;
        $keep_original_image = false;
        $wp_uploads = array();
        $new_filename = '';
        if ( null !== $reusable_imagick || is_gd_image( $image_object ) || class_exists( 'Imagick' ) ) {
            $wp_uploads = wp_upload_dir();
            // original image is always deleted in ASE Free
            $keep_original_image = false;
            // Assign new, unique file name for the converted image
            $new_filename = $this->get_converted_image_filename( $upload['file'], 'jpg', !$keep_original_image );
        }
        // When transparency inspection already decoded the PNG in Imagick, encode directly
        // from that handle to avoid decoding the file a second time.
        if ( null !== $reusable_imagick ) {
            try {
                $reusable_imagick->setImageCompressionQuality( 90 );
                $reusable_imagick->setImageFormat( 'jpg' );
                if ( $reusable_imagick->writeImage( $wp_uploads['path'] . '/' . $new_filename ) ) {
                    $converted_to_jpg = true;
                }
            } catch ( \Exception $e ) {
                $converted_to_jpg = false;
                unset($e);
            } finally {
                try {
                    $reusable_imagick->clear();
                    $reusable_imagick->destroy();
                } catch ( \Exception $cleanup_exception ) {
                    unset($cleanup_exception);
                }
            }
            // If Imagick JPEG write failed (e.g. missing JPEG delegate), fall back to GD once.
            if ( !$converted_to_jpg && ('bmp' === $file_extension || 'png' === $file_extension) ) {
                $image_object = $this->load_gd_image_from_file( $upload['file'] );
            }
        }
        // Prefer GD when JPEG encode is available. Some custom PHP builds ship GD with PNG
        // support but without imagejpeg(); guard that case and fall back to Imagick below.
        if ( !$converted_to_jpg && is_gd_image( $image_object ) && function_exists( 'imagejpeg' ) ) {
            // When conversion from BMP/PNG to JPG is successful using GD. Last parameter is JPG quality (0-100).
            if ( \imagejpeg( $image_object, $wp_uploads['path'] . '/' . $new_filename, 90 ) ) {
                $converted_to_jpg = true;
            }
        }
        $this->destroy_gd_image( $image_object );
        // Fall back to Imagick when GD image object creation failed, imagejpeg() is unavailable,
        // or GD JPEG encode returned false (skip if Imagick was already attempted via $reusable_imagick).
        if ( !$converted_to_jpg && null === $reusable_imagick && class_exists( 'Imagick' ) && !$this->exceeds_decode_pixel_limit( $upload['file'] ) ) {
            try {
                $imagick = new Imagick();
                $imagick->readImage( $upload['file'] );
                $imagick->setImageCompressionQuality( 90 );
                $imagick->setImageFormat( 'jpg' );
                // $imagick->setFormat( 'jpg' );
                if ( $imagick->writeImage( $wp_uploads['path'] . '/' . $new_filename ) ) {
                    $converted_to_jpg = true;
                }
                $imagick->clear();
                $imagick->destroy();
            } catch ( \Exception $e ) {
                $converted_to_jpg = false;
                if ( isset( $imagick ) && $imagick instanceof Imagick ) {
                    try {
                        $imagick->clear();
                        $imagick->destroy();
                    } catch ( \Exception $cleanup_exception ) {
                        unset($cleanup_exception);
                    }
                }
                unset($e);
            }
        }
        if ( $converted_to_jpg ) {
            // Delete original BMP / PNG
            if ( !$keep_original_image ) {
                unlink( $upload['file'] );
            }
            // Add converted JPG info into $upload
            $upload['file'] = $wp_uploads['path'] . '/' . $new_filename;
            $upload['url'] = $wp_uploads['url'] . '/' . $new_filename;
            $upload['type'] = 'image/jpeg';
        }
        return $upload;
    }

    /**
     * Pick a unique file name for a converted image.
     *
     * With an output format map active (e.g. jpeg => webp), wp_unique_filename()
     * also treats same-named files with the mapped extensions as conflicts. The
     * source file is still on disk at this point, so photo.webp would become
     * photo-1.webp because of photo.jpg. When the source is about to be deleted
     * that conflict is not real. wp_handle_upload() already checked the source
     * name against those alternate names, so the map is set aside here. Exact
     * matches and sub-size names are still checked.
     *
     * @since 9.3.1
     *
     * @param string $source_file        Absolute path of the image being converted.
     * @param string $new_extension      Extension of the converted image, without the dot.
     * @param bool   $will_delete_source Whether the source file is deleted after conversion.
     * @return string Unique file name (basename) in the source file's directory.
     */
    private function get_converted_image_filename( $source_file, $new_extension, $will_delete_source ) {
        $directory = dirname( $source_file );
        $source_ext = pathinfo( $source_file, PATHINFO_EXTENSION );
        $source_name = wp_basename( $source_file, ( '' !== $source_ext ? '.' . $source_ext : '' ) );
        $new_filename = $source_name . '.' . $new_extension;
        if ( !$will_delete_source ) {
            return wp_unique_filename( $directory, $new_filename );
        }
        add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
        $new_filename = wp_unique_filename( $directory, $new_filename );
        remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
        return $new_filename;
    }

    /**
     * Load a raster image into a GD object from file bytes.
     *
     * Modeled on WP_Image_Editor_GD::load(). imagecreatefromstring() detects
     * the format from the binary signature, so a valid JPEG, GIF, WebP, or BMP
     * stored with a .png name still becomes an image. The silence matches core:
     * a non-image sideloaded by a demo importer must not emit a warning.
     *
     * @since 9.2.0
     *
     * @param string $file Absolute path to the image file.
     * @return GdImage|resource|false GD image on success, false otherwise.
     */
    private function load_gd_image_from_file( $file ) {
        if ( !is_string( $file ) || '' === $file || !is_file( $file ) || !is_readable( $file ) ) {
            return false;
        }
        if ( !function_exists( 'imagecreatefromstring' ) ) {
            return false;
        }
        if ( $this->exceeds_decode_pixel_limit( $file ) ) {
            return false;
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'image' );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $contents = file_get_contents( $file );
        if ( !is_string( $contents ) || '' === $contents ) {
            return false;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See method docblock. Matches WP_Image_Editor_GD::load().
        $image = @imagecreatefromstring( $contents );
        if ( !is_gd_image( $image ) ) {
            return false;
        }
        return $image;
    }

    /**
     * Free a GD image created while inspecting or converting an upload.
     *
     * @since 9.2.0
     *
     * @param mixed $image GD image, or false when loading failed.
     */
    private function destroy_gd_image( $image ) {
        if ( is_resource( $image ) && is_gd_image( $image ) && function_exists( 'imagedestroy' ) ) {
            imagedestroy( $image );
        }
    }

    /**
     * Inspect a PNG file's binary header (IHDR and chunks before IDAT) without decoding pixel data.
     *
     * Per ISO/IEC 15948, grayscale (0), RGB (2), and indexed-palette (3) PNGs have no alpha
     * channel and can only contain transparency when a tRNS chunk precedes the first IDAT chunk.
     *
     * @since 9.5.2
     *
     * @param string $file Absolute path to the file.
     * @return array {
     *     Header inspection result.
     *
     *     @type bool $is_png                Whether the file starts with the 8-byte PNG signature.
     *     @type bool $valid                 Whether the PNG header structure is valid (when is_png is true).
     *     @type int  $width                 Image width from IHDR (when valid).
     *     @type int  $height                Image height from IHDR (when valid).
     *     @type int  $color_type            PNG color type from IHDR (when valid).
     *     @type bool $can_have_transparency False when header proves the PNG is 100% opaque (when valid).
     * }
     */
    private function inspect_png_header( $file ) {
        if ( !is_string( $file ) || '' === $file || !is_file( $file ) || !is_readable( $file ) ) {
            return array(
                'is_png' => false,
            );
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $file_size = @filesize( $file );
        if ( false === $file_size || $file_size < 8 ) {
            return array(
                'is_png' => false,
            );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
        $fp = @fopen( $file, 'rb' );
        if ( !is_resource( $fp ) ) {
            return array(
                'is_png' => false,
            );
        }
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            $head = fread( $fp, 33 );
            if ( !is_string( $head ) || strlen( $head ) < 8 || "\x89PNG\r\n\x1a\n" !== substr( $head, 0, 8 ) ) {
                return array(
                    'is_png' => false,
                );
            }
            if ( strlen( $head ) < 33 ) {
                return array(
                    'is_png' => true,
                    'valid'  => false,
                );
            }
            $ihdr = unpack( 'Nlength/a4type/Nwidth/Nheight/Cbit_depth/Ccolor_type', substr( $head, 8, 18 ) );
            if ( !is_array( $ihdr ) ) {
                return array(
                    'is_png' => true,
                    'valid'  => false,
                );
            }
            $ihdr_length = (int) $ihdr['length'];
            $ihdr_type = (string) $ihdr['type'];
            $width = (int) $ihdr['width'];
            $height = (int) $ihdr['height'];
            $bit_depth = (int) $ihdr['bit_depth'];
            $color_type = (int) $ihdr['color_type'];
            if ( 13 !== $ihdr_length || 'IHDR' !== $ihdr_type || $width <= 0 || $height <= 0 || !in_array( $bit_depth, array(
                1,
                2,
                4,
                8,
                16
            ), true ) || !in_array( $color_type, array(
                0,
                2,
                3,
                4,
                6
            ), true ) ) {
                return array(
                    'is_png' => true,
                    'valid'  => false,
                );
            }
            // Color types 4 (grayscale + alpha) and 6 (RGBA) carry a dedicated alpha channel.
            if ( 4 === $color_type || 6 === $color_type ) {
                return array(
                    'is_png'                => true,
                    'valid'                 => true,
                    'width'                 => $width,
                    'height'                => $height,
                    'color_type'            => $color_type,
                    'can_have_transparency' => true,
                );
            }
            // For color types 0, 2, and 3, walk chunks before IDAT looking for tRNS.
            $offset = 33;
            $chunks_read = 0;
            $max_chunks = 256;
            $saw_trns = false;
            $saw_idat = false;
            while ( $chunks_read < $max_chunks && $offset + 8 <= $file_size ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                $chunk_header = fread( $fp, 8 );
                if ( !is_string( $chunk_header ) || 8 !== strlen( $chunk_header ) ) {
                    return array(
                        'is_png' => true,
                        'valid'  => false,
                    );
                }
                $chunk = unpack( 'Nlength/a4type', $chunk_header );
                if ( !is_array( $chunk ) ) {
                    return array(
                        'is_png' => true,
                        'valid'  => false,
                    );
                }
                $chunk_length = (int) $chunk['length'];
                $chunk_type = (string) $chunk['type'];
                $chunks_read++;
                // Per PNG spec, chunk length cannot exceed 2^31 - 1 and must fit inside the file.
                if ( $chunk_length < 0 || $chunk_length > 2147483647 || (float) $offset + 12.0 + (float) $chunk_length > (float) $file_size ) {
                    return array(
                        'is_png' => true,
                        'valid'  => false,
                    );
                }
                if ( 'IDAT' === $chunk_type ) {
                    $saw_idat = true;
                    break;
                }
                if ( 'IEND' === $chunk_type ) {
                    return array(
                        'is_png' => true,
                        'valid'  => false,
                    );
                }
                if ( 'tRNS' === $chunk_type ) {
                    if ( 3 === $color_type && $chunk_length > 0 && $chunk_length <= 256 ) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                        $trns_data = fread( $fp, $chunk_length );
                        if ( !is_string( $trns_data ) || strlen( $trns_data ) !== $chunk_length ) {
                            return array(
                                'is_png' => true,
                                'valid'  => false,
                            );
                        }
                        // Palette tRNS bytes < 0xFF denote transparent palette entries.
                        for ($i = 0; $i < $chunk_length; $i++) {
                            if ( ord( $trns_data[$i] ) < 255 ) {
                                $saw_trns = true;
                                break;
                            }
                        }
                        if ( $saw_trns ) {
                            break;
                        }
                        // All tRNS palette entries were 0xFF (fully opaque); skip CRC and continue to IDAT.
                        if ( 0 !== fseek( $fp, 4, SEEK_CUR ) ) {
                            return array(
                                'is_png' => true,
                                'valid'  => false,
                            );
                        }
                        $offset += 12 + $chunk_length;
                        continue;
                    }
                    $saw_trns = true;
                    break;
                }
                // Skip chunk payload + 4-byte CRC without loading chunk contents into memory.
                if ( 0 !== fseek( $fp, $chunk_length + 4, SEEK_CUR ) ) {
                    return array(
                        'is_png' => true,
                        'valid'  => false,
                    );
                }
                $offset += 12 + $chunk_length;
            }
            if ( !$saw_trns && !$saw_idat ) {
                return array(
                    'is_png' => true,
                    'valid'  => false,
                );
            }
            return array(
                'is_png'                => true,
                'valid'                 => true,
                'width'                 => $width,
                'height'                => $height,
                'color_type'            => $color_type,
                'can_have_transparency' => $saw_trns,
            );
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose( $fp );
        }
    }

    /**
     * Get the total pixel count of an image from its header without decoding pixel data.
     *
     * Returns a float to avoid 32-bit integer overflow on crafted dimensions,
     * or null when image dimensions cannot be determined.
     *
     * @since 9.5.2
     *
     * @param string     $file       Absolute path to the image file.
     * @param array|null $png_header Optional pre-inspected result from inspect_png_header().
     * @return float|null Total pixel count, or null if unknown/invalid.
     */
    private function get_image_pixel_count( $file, $png_header = null ) {
        if ( is_array( $png_header ) && !empty( $png_header['is_png'] ) && !empty( $png_header['valid'] ) ) {
            $width = ( isset( $png_header['width'] ) ? (int) $png_header['width'] : 0 );
            $height = ( isset( $png_header['height'] ) ? (int) $png_header['height'] : 0 );
            if ( $width > 0 && $height > 0 ) {
                return (float) $width * (float) $height;
            }
        }
        if ( !is_string( $file ) || '' === $file || !is_file( $file ) || !is_readable( $file ) ) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $size = ( function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $file ) : @getimagesize( $file ) );
        if ( !is_array( $size ) || empty( $size[0] ) || empty( $size[1] ) ) {
            return null;
        }
        $width = (int) $size[0];
        $height = (int) $size[1];
        if ( $width <= 0 || $height <= 0 ) {
            return null;
        }
        return (float) $width * (float) $height;
    }

    /**
     * Whether an image file's dimensions exceed the maximum safe pixel budget for decoding.
     *
     * @since 9.5.2
     *
     * @param string $file Absolute path to the image file.
     * @return bool True when known dimensions exceed the decode cap.
     */
    private function exceeds_decode_pixel_limit( $file ) {
        $pixels = $this->get_image_pixel_count( $file );
        if ( null === $pixels ) {
            return false;
        }
        $max_decode_pixels = self::MAX_DECODE_PIXELS;
        if ( function_exists( 'apply_filters' ) ) {
            $max_decode_pixels = (int) apply_filters( 'asenha_image_upload_control_max_decode_pixels', $max_decode_pixels, $file );
        }
        return $max_decode_pixels > 0 && $pixels > (float) $max_decode_pixels;
    }

    /**
     * Detect whether an Imagick image contains any non-opaque pixel.
     *
     * Asks ImageMagick first with the %[opaque] escape, which runs IsOpaqueImage()
     * (ImageMagick 6) or IsImageOpaque() (ImageMagick 7) in C. The result does not
     * depend on how the alpha channel is scaled.
     *
     * Falls back to the alpha channel range. ImageMagick 6 and 7 both report that
     * range as alpha, where QuantumRange is fully opaque: ImageMagick 6's
     * GetImageChannelRange() returns QuantumRange - opacity, not raw opacity. Any
     * minimum below QuantumRange means at least one pixel is not fully opaque,
     * which also covers uniformly semi-transparent or fully transparent images.
     *
     * @since 9.5.2
     * @since 9.5.2 Uses %[opaque] first, and reads the alpha range the same way on
     *              ImageMagick 6 and 7. The earlier ImageMagick 6 branch treated
     *              every image with an alpha channel as transparent.
     *
     * @param Imagick $imagick Loaded Imagick instance.
     * @return bool True when at least one pixel has transparency.
     */
    private function imagick_has_transparency( Imagick $imagick ) {
        if ( !$imagick->getImageAlphaChannel() ) {
            return false;
        }
        if ( method_exists( $imagick, 'identifyFormat' ) ) {
            try {
                $opaque = strtolower( trim( (string) $imagick->identifyFormat( '%[opaque]' ) ) );
                if ( 'true' === $opaque ) {
                    return false;
                }
                if ( 'false' === $opaque ) {
                    return true;
                }
            } catch ( \Exception $e ) {
                unset($e);
            }
        }
        $alpha_range = $imagick->getImageChannelRange( Imagick::CHANNEL_ALPHA );
        $quantum_info = Imagick::getQuantumRange();
        $quantum_range = ( isset( $quantum_info['quantumRangeLong'] ) ? (float) $quantum_info['quantumRangeLong'] : 65535.0 );
        // Alpha scale on ImageMagick 6 and 7 (QuantumRange = fully opaque). The 0.5
        // margin absorbs float rounding in HDRI builds.
        return (float) $alpha_range['minima'] < $quantum_range - 0.5;
    }

    /**
     * Detect whether a decoded GD image contains any non-opaque pixel.
     *
     * Uses palette-level precheck for indexed images and direct 7-bit alpha
     * channel bitmasking for truecolor images (avoiding per-pixel array allocations).
     *
     * @since 9.5.2
     *
     * @param \GdImage|resource $image_object Valid GD image handle.
     * @return bool True when at least one pixel has alpha > 0.
     */
    private function gd_image_has_transparency( $image_object ) {
        $width = \imagesx( $image_object );
        $height = \imagesy( $image_object );
        if ( $width <= 0 || $height <= 0 ) {
            return false;
        }
        if ( !\imageistruecolor( $image_object ) ) {
            $transparent_indices = array();
            $palette_total = \imagecolorstotal( $image_object );
            for ($i = 0; $i < $palette_total; $i++) {
                $rgba = \imagecolorsforindex( $image_object, $i );
                if ( isset( $rgba['alpha'] ) && $rgba['alpha'] > 0 ) {
                    $transparent_indices[$i] = true;
                }
            }
            $transparent_color = \imagecolortransparent( $image_object );
            if ( $transparent_color >= 0 ) {
                $transparent_indices[$transparent_color] = true;
            }
            if ( empty( $transparent_indices ) ) {
                return false;
            }
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $color_index = \imagecolorat( $image_object, $x, $y );
                    if ( isset( $transparent_indices[$color_index] ) ) {
                        return true;
                    }
                }
            }
            return false;
        }
        // Truecolor GD pixels store 7-bit alpha in bits 24..30 (0 = opaque, 127 = transparent).
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ( (\imagecolorat( $image_object, $x, $y ) >> 24 & 0x7f) > 0 ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a PNG file has at least one transparent / alpha pixel.
     *
     * Fast-paths opaque RGB/Grayscale/Palette PNGs via binary IHDR/tRNS header
     * inspection without decoding pixel data. For images that can carry alpha,
     * enforces a pixel cap (default 25M pixels, failing closed to transparent)
     * and prefers Imagick over GD to avoid CPU/memory DoS.
     *
     * Results are cached per file path for the current request because
     * `image_editor_output_format` can run once per intermediate size.
     *
     * A file that cannot be decoded or exceeds the pixel cap returns true.
     * Callers treat true as "do not convert", so an undecodable or oversized
     * file is left as uploaded instead of being treated as an opaque PNG.
     *
     * @since 9.1.2
     * @since 9.5.2 Added PNG IHDR/tRNS fast-path, pixel cap, Imagick preference, and optional handle reuse.
     *
     * @param string $file             Absolute path to the PNG file.
     * @param mixed  $reusable_image   Optional out-param receiving the decoded Imagick/GD handle when opaque and $capture_reusable is true.
     * @param bool   $capture_reusable Whether to keep and return the decoded opaque image handle so the caller can avoid double-decoding.
     * @return bool True when a transparent pixel is found, the pixel cap is exceeded, or the file cannot be decoded.
     */
    private function png_has_transparency( $file, &$reusable_image = null, $capture_reusable = false ) {
        $reusable_image = null;
        if ( array_key_exists( $file, $this->png_transparency_cache ) ) {
            return $this->png_transparency_cache[$file];
        }
        if ( !is_string( $file ) || '' === $file || !is_file( $file ) || !is_readable( $file ) ) {
            $this->png_transparency_cache[$file] = true;
            return true;
        }
        // Step 1: Inspect PNG binary header (IHDR + pre-IDAT chunks) without decoding.
        $png_header = $this->inspect_png_header( $file );
        if ( !empty( $png_header['is_png'] ) ) {
            if ( empty( $png_header['valid'] ) ) {
                // Malformed PNG header: fail closed to transparent (do not convert).
                $this->png_transparency_cache[$file] = true;
                return true;
            }
            if ( empty( $png_header['can_have_transparency'] ) ) {
                // Header guarantees zero transparency (no alpha channel and no transparent tRNS).
                $this->png_transparency_cache[$file] = false;
                return false;
            }
        }
        // Step 2: Enforce pixel cap before decoding any pixel data (fail closed to transparent).
        $max_scan_pixels = self::MAX_TRANSPARENCY_SCAN_PIXELS;
        if ( function_exists( 'apply_filters' ) ) {
            $max_scan_pixels = (int) apply_filters( 'asenha_image_upload_control_max_png_scan_pixels', $max_scan_pixels, $file );
        }
        $pixel_count = $this->get_image_pixel_count( $file, $png_header );
        if ( null === $pixel_count || $max_scan_pixels > 0 && $pixel_count > (float) $max_scan_pixels ) {
            $this->png_transparency_cache[$file] = true;
            return true;
        }
        // Step 3: Prefer Imagick (native C channel range check) over GD.
        if ( class_exists( 'Imagick' ) ) {
            $imagick = null;
            try {
                $imagick = new Imagick();
                $imagick->readImage( $file );
                $is_transparent = $this->imagick_has_transparency( $imagick );
                if ( !$is_transparent && $capture_reusable ) {
                    $reusable_image = $imagick;
                } else {
                    $imagick->clear();
                    $imagick->destroy();
                }
                $this->png_transparency_cache[$file] = $is_transparent;
                return $is_transparent;
            } catch ( \Exception $e ) {
                if ( $imagick instanceof Imagick ) {
                    try {
                        $imagick->clear();
                        $imagick->destroy();
                    } catch ( \Exception $cleanup_exception ) {
                        unset($cleanup_exception);
                    }
                }
                unset($e);
            }
        }
        // Step 4: Bounded GD fallback when Imagick is unavailable or failed to decode.
        $image_object = $this->load_gd_image_from_file( $file );
        if ( is_gd_image( $image_object ) ) {
            $decoded_pixels = (float) \imagesx( $image_object ) * (float) \imagesy( $image_object );
            if ( $max_scan_pixels > 0 && $decoded_pixels > (float) $max_scan_pixels ) {
                $this->destroy_gd_image( $image_object );
                $this->png_transparency_cache[$file] = true;
                return true;
            }
            $is_transparent = $this->gd_image_has_transparency( $image_object );
            if ( !$is_transparent && $capture_reusable ) {
                $reusable_image = $image_object;
            } else {
                $this->destroy_gd_image( $image_object );
            }
            $this->png_transparency_cache[$file] = $is_transparent;
            return $is_transparent;
        }
        // Undecodable file: fail closed to transparent (do not convert).
        $this->png_transparency_cache[$file] = true;
        return true;
    }

    /**
     * Whether PNG should be mapped to JPEG in `image_editor_output_format`.
     *
     * WordPress calls this filter with the source path first, then again with
     * an empty filename (`make_subsize`) or a destination path that does not
     * exist yet. Remember the last readable PNG and inspect that file when
     * the current path cannot be read. Fail closed (keep PNG) when no source
     * is available — empty filename must not imply PNG→JPEG.
     *
     * @since 9.1.2
     *
     * @param string $filename  Path passed to the output format filter.
     * @param string $mime_type Source mime type passed to the filter.
     * @return bool
     */
    private function should_convert_png_to_jpeg( $filename, $mime_type ) {
        $inspect = $filename;
        $is_png = 'image/png' === $mime_type || '' !== $filename && 'png' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( '' !== $filename && is_readable( $filename ) && $is_png ) {
            $this->png_source_file = $filename;
        } elseif ( '' === $filename || !is_readable( $filename ) ) {
            $inspect = $this->png_source_file;
        }
        if ( '' === $inspect || !is_readable( $inspect ) ) {
            return false;
        }
        $inspect_is_png = 'image/png' === $mime_type || 'png' === strtolower( pathinfo( $inspect, PATHINFO_EXTENSION ) );
        if ( $inspect_is_png && $this->png_has_transparency( $inspect ) ) {
            return false;
        }
        return true;
    }

    /**
     * Generate a WebP image from a PNG or JPEG file with GD.
     *
     * @since 6.9.11
     *
     * @param string $file                     Absolute path to the source image.
     * @param string $file_extension           Source extension: png, jpg, or jpeg.
     * @param string $webp_path                Destination path for the WebP file.
     * @param int    $webp_conversion_quality  WebP quality from 0 to 100.
     * @return bool True when the WebP file was written.
     */
    public function gd_generate_webp(
        $file,
        $file_extension,
        $webp_path,
        $webp_conversion_quality
    ) {
        $image_object = $this->load_gd_image_from_file( $file );
        if ( !is_gd_image( $image_object ) ) {
            return false;
        }
        if ( 'png' == $file_extension && $this->png_is_transparent && function_exists( 'imagepalettetotruecolor' ) ) {
            \imagepalettetotruecolor( $image_object );
        }
        $created = false;
        // Second parameter is file path, last parameter is WebP quality (0-100).
        if ( function_exists( 'imagewebp' ) ) {
            $created = \imagewebp( $image_object, $webp_path, $webp_conversion_quality );
        }
        $this->destroy_gd_image( $image_object );
        return (bool) $created;
    }

    /**
     * Checks the filename before it is uploaded to WordPress and
     * runs the fix_image_orientation function in case its needed.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L172
     *
     * @access public
     *
     * @hook wp_handle_upload_prefilter
     *
     * @param array $file An array of data for a single file.
     *
     * @return array An array of data for a single file.
     */
    public function prefilter_maybe_fix_image_orientation( $file ) {
        if ( $this->is_client_side_processing_enabled() && $this->is_client_side_upload_request() ) {
            return $file;
        }
        // Get the file extension
        // $suffix = substr( $file['name'], strrpos( $file['name'], '.', -1 ) + 1 );
        $suffix = pathinfo( $file['name'], PATHINFO_EXTENSION );
        if ( in_array( strtolower( $suffix ), array('jpg', 'jpeg', 'tiff'), true ) ) {
            $this->fix_image_orientation( $file['tmp_name'] );
        }
        return $file;
    }

    /**
     * Checks the filename before it is uploaded to WordPress and
     * runs the fix_image_orientation function in case its needed.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L150
     *
     * @access public
     *
     * @hook wp_handle_upload
     *
     * @param array $file {
     *    Array of upload data.
     *
     *     @type string $file Filename of the newly-uploaded file.
     *     @type string $url  URL of the uploaded file.
     *     @type string $type File type.
     * }
     *
     * @return array Array of upload data.
     */
    public function maybe_fix_image_orientation( $file ) {
        if ( $this->is_client_side_processing_enabled() && $this->is_client_side_upload_request() ) {
            return $file;
        }
        $suffix = substr( $file['file'], strrpos( $file['file'], '.', -1 ) + 1 );
        if ( in_array( strtolower( $suffix ), array('jpg', 'jpeg', 'tiff'), true ) ) {
            $this->fix_image_orientation( $file['file'] );
        }
        return $file;
    }

    /**
     * Fixes the orientation of the image based on exif data
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L191
     *
     * @access public
     *
     * @param string $file Path of the file.
     *
     * @return void
     */
    public function fix_image_orientation( $file ) {
        if ( !isset( $this->orientation_fixed[$file] ) ) {
            $exif = @exif_read_data( $file );
            if ( isset( $exif ) && isset( $exif['Orientation'] ) && $exif['Orientation'] > 1 ) {
                // Need it so that image editors are available to us.
                // include_once ABSPATH . 'wp-admin/includes/image-edit.php';
                // Calculate the operations we need to perform on the image.
                $operations = $this->calculate_flip_and_rotate( $file, $exif );
                if ( false !== $operations ) {
                    // Lets flip flop and rotate the image as needed.
                    $this->do_flip_and_rotate( $file, $operations );
                }
            }
        }
    }

    /**
     * Calculate the flips and rotations image will need to do to fix its orientation.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L225
     *
     * @access private
     *
     * @param string $file Path of the file.
     *
     * @param array  $exif Exif data of the image.
     *
     * @return array|bool Array of operations to be performed on the image,
     *                    false if no operations are needed.
     */
    private function calculate_flip_and_rotate( $file, $exif ) {
        $rotator = false;
        $flipper = false;
        $orientation = 0;
        // Lets switch to the orientation defined in the exif data.
        switch ( $exif['Orientation'] ) {
            case 1:
                // We don't want to fix an already correct image :).
                $this->orientation_fixed[$file] = true;
                return false;
            case 2:
                $flipper = array(false, true);
                break;
            case 3:
                $orientation = -180;
                $rotator = true;
                break;
            case 4:
                $flipper = array(true, false);
                break;
            case 5:
                $orientation = -90;
                $rotator = true;
                $flipper = array(false, true);
                break;
            case 6:
                $orientation = -90;
                $rotator = true;
                break;
            case 7:
                $orientation = -270;
                $rotator = true;
                $flipper = array(false, true);
                break;
            case 8:
            case 9:
                $orientation = -270;
                $rotator = true;
                break;
            default:
                $orientation = 0;
                $rotator = true;
                break;
        }
        return compact( 'orientation', 'rotator', 'flipper' );
    }

    /**
     * Flips and rotates the image based on the parameters provided.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L299
     *
     * @access private
     *
     * @param string $file Path of the file.
     *
     * @param array  $operations {
     *      Array of operations to be performed on the image.
     *
     *      @type bool       $rotator Whether to rotate the image or not.
     *      @type int        $orientation Amount of rotation to be performed in degrees.
     *      @type array|bool $flipper {
     *          Whether to flip the image or not, false if no flipping needed.
     *
     *          @type bool $0 Flip along Horizontal Axis.
     *          @type bool $1 Flip along Vertical Axis.
     *      }
     * }
     *
     * @return bool Returns true if operations were successful, false otherwise.
     */
    private function do_flip_and_rotate( $file, $operations ) {
        $editor = wp_get_image_editor( $file );
        // If GD Library is being used, then we need to store metadata to restore later.
        if ( 'WP_Image_Editor_GD' === get_class( $editor ) ) {
            include_once ABSPATH . 'wp-admin/includes/image.php';
            $this->previous_meta[$file] = wp_read_image_metadata( $file );
        }
        if ( !is_wp_error( $editor ) ) {
            // Lets rotate and flip the image based on exif orientation.
            if ( true === $operations['rotator'] ) {
                $editor->rotate( $operations['orientation'] );
            }
            if ( false !== $operations['flipper'] ) {
                $editor->flip( $operations['flipper'][0], $operations['flipper'][1] );
            }
            $editor->save( $file );
            $this->orientation_fixed[$file] = true;
            add_filter(
                'wp_read_image_metadata',
                array($this, 'restore_meta_data'),
                10,
                2
            );
            return true;
        }
        return false;
    }

    /**
     * Restores the meta data of the image after being processed.
     *
     * WordPress' Imagick Library does not need this, but GD library
     * removes metadata from the image upon rotation or flip so this
     * method restores those values.
     *
     * @since 7.5.0
     * @link https://plugins.trac.wordpress.org/browser/fix-image-rotation/tags/2.2.2/includes/class-fix-image-rotation.php#L341
     *
     * @hook wp_read_image_metadata
     *
     * @param array  $meta Image meta data.
     * @param string $file Path to image file.
     *
     * @return array Image meta data.
     */
    public function restore_meta_data( $meta, $file ) {
        if ( isset( $this->previous_meta[$file] ) ) {
            $meta = $this->previous_meta[$file];
            // Setting the Orientation meta to the new value after fixing the rotation.
            $meta['orientation'] = 1;
            return $meta;
        }
        return $meta;
    }

    /**
     * Whether browser-based libvips processing is enabled for Image Upload Control.
     *
     * Absent option defaults to true on WordPress 7.1+.
     *
     * @since 9.2.0
     *
     * @param array|null $options Optional cached plugin options.
     * @return bool
     */
    public function is_client_side_processing_enabled( $options = null ) {
        if ( !function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
            return false;
        }
        if ( null === $options ) {
            $options = get_option( ASENHA_SLUG_U, array() );
        }
        if ( !is_array( $options ) || !array_key_exists( 'image_upload_control_client_side_processing', $options ) ) {
            return true;
        }
        return (bool) $options['image_upload_control_client_side_processing'];
    }

    /**
     * Disable Core client-side media processing when the ASE checkbox is off.
     *
     * @since 9.2.0
     *
     * @param bool $enabled Whether Core client-side processing is enabled.
     * @return bool
     */
    public function maybe_disable_client_side_media_processing( $enabled ) {
        if ( !$this->is_client_side_processing_enabled() ) {
            return false;
        }
        return $enabled;
    }

    /**
     * Map ASE max dimensions onto Core's longest-side threshold for wasm-vips.
     *
     * @since 9.2.0
     * @since 9.5.3 Keeps Core's threshold for images with the '-nr' suffix.
     *
     * @param int|bool $threshold     Current big image size threshold.
     * @param array    $imagesize     Image size data from Core.
     * @param string   $file          Full path to the uploaded image, if known.
     * @param int      $attachment_id Attachment ID, if known.
     * @return int|bool
     */
    public function maybe_set_big_image_size_threshold(
        $threshold,
        $imagesize = array(),
        $file = '',
        $attachment_id = 0
    ) {
        if ( !$this->is_client_side_processing_enabled() ) {
            return $threshold;
        }
        // Images with the '-nr' suffix are not resized to ASE's max dimensions.
        if ( $this->is_excluded_from_processing( $file ) ) {
            return $threshold;
        }
        if ( !$this->should_map_client_side_filters() ) {
            return $threshold;
        }
        $options = get_option( ASENHA_SLUG_U, array() );
        $max_width = ( isset( $options['image_max_width'] ) ? intval( $options['image_max_width'] ) : 1920 );
        $max_height = ( isset( $options['image_max_height'] ) ? intval( $options['image_max_height'] ) : 1920 );
        if ( $max_width < 1 ) {
            $max_width = 1920;
        }
        if ( $max_height < 1 ) {
            $max_height = 1920;
        }
        return max( $max_width, $max_height );
    }

    /**
     * Map ASE conversion settings onto Core's output format filter for wasm-vips.
     *
     * @since 9.2.0
     *
     * @param array  $formats   Mime-type conversion map.
     * @param string $filename  Path to the image being converted, if known.
     * @param string $mime_type Source mime type, if known.
     * @return array
     */
    public function maybe_set_image_editor_output_format( $formats, $filename = '', $mime_type = '' ) {
        if ( !is_array( $formats ) ) {
            $formats = array();
        }
        // Core passes a null file name for sub-size saves: check the image they come from.
        if ( is_string( $filename ) && '' !== $filename ) {
            $this->output_format_source = $filename;
        }
        $source = ( is_string( $filename ) && '' !== $filename ? $filename : $this->output_format_source );
        // Images with the '-nr' suffix keep their format, e.g. birds-nr.png.
        if ( $this->is_excluded_from_processing( $source ) ) {
            return $formats;
        }
        if ( !$this->is_client_side_processing_enabled() ) {
            return $formats;
        }
        if ( !$this->should_map_client_side_filters() ) {
            return $formats;
        }
        $options = get_option( ASENHA_SLUG_U, array() );
        $disable_image_conversion = false;
        if ( $disable_image_conversion ) {
            return $formats;
        }
        if ( $this->should_convert_png_to_jpeg( (string) $filename, (string) $mime_type ) ) {
            $formats['image/png'] = 'image/jpeg';
        }
        return $formats;
    }

    /**
     * Map ASE quality settings onto Core's editor quality filter for wasm-vips.
     *
     * @since 9.2.0
     *
     * @param int    $quality    Quality on a 1-100 scale.
     * @param string $mime_type  Output mime type.
     * @param array  $size       Size data from Core.
     * @return int
     */
    public function maybe_set_editor_quality( $quality, $mime_type = '', $size = array() ) {
        if ( !$this->is_client_side_processing_enabled() ) {
            return $quality;
        }
        return $quality;
    }

    /**
     * Map ASE JPEG quality onto the legacy jpeg_quality filter.
     *
     * @since 9.2.0
     *
     * @param int $quality Quality on a 1-100 scale.
     * @return int
     */
    public function maybe_set_jpeg_quality( $quality ) {
        return $this->maybe_set_editor_quality( $quality, 'image/jpeg' );
    }

    /**
     * Delete the oversized original after client-side finalize.
     *
     * The scaled file stays as the attachment. This removes only the original
     * named in the metadata passed into the filter. That metadata has not been
     * saved yet. A repeated finalize deletes nothing once that original is gone.
     *
     * @since 9.2.0
     * @since 9.3.1 Resolves the original from incoming metadata. Stored metadata
     *              has no original_image on the first finalize, so
     *              wp_get_original_image_path() would return the scaled file.
     *
     * @param array  $metadata      Attachment metadata.
     * @param int    $attachment_id Attachment ID.
     * @param string $context       Filter context: create or update.
     * @return array
     */
    public function maybe_delete_original_image_after_client_side_processing( $metadata, $attachment_id, $context = 'create' ) {
        if ( 'update' !== $context ) {
            return $metadata;
        }
        if ( !$this->is_client_side_processing_enabled() ) {
            return $metadata;
        }
        if ( !$this->is_client_side_upload_request() ) {
            return $metadata;
        }
        if ( empty( $metadata['original_image'] ) || !is_string( $metadata['original_image'] ) ) {
            return $metadata;
        }
        $original_image = $metadata['original_image'];
        if ( false !== strpos( $original_image, '-nr.' ) ) {
            return $metadata;
        }
        $attached_file = get_attached_file( $attachment_id );
        if ( !is_string( $attached_file ) || '' === $attached_file ) {
            return $metadata;
        }
        if ( false !== strpos( $attached_file, '-nr.' ) ) {
            return $metadata;
        }
        $this->maybe_delete_pre_conversion_original( $attachment_id, $attached_file, $metadata );
        /*
         * Core stores original_image as a basename in the attachment directory.
         * Reject anything else so a finalize payload cannot point cleanup at
         * another path. The active scaled file is never a deletion candidate.
         */
        $original_basename = wp_basename( $original_image );
        if ( !$this->is_plain_basename( $original_image ) || wp_basename( $attached_file ) === $original_basename ) {
            unset($metadata['original_image']);
            return $metadata;
        }
        $directory = dirname( $attached_file );
        $original_path = path_join( $directory, $original_basename );
        $real_original = realpath( $original_path );
        $real_attached = realpath( $attached_file );
        if ( is_string( $real_original ) && is_string( $real_attached ) ) {
            $real_original = wp_normalize_path( $real_original );
            $real_attached = wp_normalize_path( $real_attached );
            if ( $real_original === $real_attached ) {
                unset($metadata['original_image']);
                return $metadata;
            }
        }
        // Already removed, including a retried finalize. Drop the stale key.
        if ( !is_file( $original_path ) ) {
            unset($metadata['original_image']);
            return $metadata;
        }
        // Leave original_image set when the file is real but could not be deleted.
        if ( wp_delete_file_from_directory( $original_path, $directory ) ) {
            unset($metadata['original_image']);
        }
        return $metadata;
    }

    /**
     * Delete the pre-conversion original that finalize is about to forget.
     *
     * When the server converts the upload on create (e.g. photo.jpg to
     * photo.webp), stored metadata records original_image = photo.jpg. A scaled
     * sideload then sends original_image = photo.webp, and finalize overwrites
     * the stored value with it. Without this, photo.jpg stays on disk with no
     * metadata pointing at it. It survives attachment deletion, and the next
     * upload with the same name gets a "-1" suffix.
     *
     * Stored metadata is read here because finalize has not saved yet.
     *
     * @since 9.3.1
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $attached_file Absolute path of the active attached file.
     * @param array  $metadata      Incoming attachment metadata.
     */
    private function maybe_delete_pre_conversion_original( $attachment_id, $attached_file, $metadata ) {
        $stored_metadata = wp_get_attachment_metadata( $attachment_id, true );
        if ( !is_array( $stored_metadata ) || empty( $stored_metadata['original_image'] ) || !is_string( $stored_metadata['original_image'] ) ) {
            return;
        }
        $stored_original = $stored_metadata['original_image'];
        if ( !$this->is_plain_basename( $stored_original ) || false !== strpos( $stored_original, '-nr.' ) ) {
            return;
        }
        // Still referenced by the metadata being saved, or the active file itself.
        $referenced = array(wp_basename( $attached_file ));
        foreach ( array('original_image', 'file') as $key ) {
            if ( !empty( $metadata[$key] ) && is_string( $metadata[$key] ) ) {
                $referenced[] = wp_basename( $metadata[$key] );
            }
        }
        if ( in_array( $stored_original, $referenced, true ) ) {
            return;
        }
        $directory = dirname( $attached_file );
        $original_path = path_join( $directory, $stored_original );
        if ( !is_file( $original_path ) ) {
            return;
        }
        $real_original = realpath( $original_path );
        $real_attached = realpath( $attached_file );
        if ( !is_string( $real_original ) || is_string( $real_attached ) && wp_normalize_path( $real_original ) === wp_normalize_path( $real_attached ) ) {
            return;
        }
        wp_delete_file_from_directory( $original_path, $directory );
    }

    /**
     * Whether a metadata file name is a plain basename.
     *
     * Core stores original_image as a basename in the attachment directory.
     * Anything else (a path, "." or "..") is rejected so cleanup cannot be
     * pointed outside that directory.
     *
     * @since 9.3.1
     *
     * @param string $name File name from attachment metadata.
     * @return bool
     */
    private function is_plain_basename( $name ) {
        return wp_basename( $name ) === $name && '.' !== $name && '..' !== $name && false === strpos( $name, '/' ) && false === strpos( $name, '\\' );
    }

    /**
     * Whether an image file name carries the '-nr' (no resize / no conversion) suffix.
     *
     * Also matches the names Core derives from such a file: -scaled, -rotated
     * and -{width}x{height} sub-sizes, e.g. bird-nr-scaled.png or
     * bird-nr-300x200.png. Case-sensitive, like the other '-nr.' checks.
     *
     * @since 9.5.3
     *
     * @param string $path File path or file name.
     * @return bool
     */
    private function is_excluded_from_processing( $path ) {
        if ( !is_string( $path ) || '' === $path ) {
            return false;
        }
        return 1 === preg_match( '/-nr(?:-(?:scaled|rotated|\\d+x\\d+))*\\.[^.\\/\\\\]+$/', wp_basename( $path ) );
    }

    /**
     * Whether ASE settings should be mapped onto Core client-side filters.
     *
     * @since 9.2.0
     *
     * @param array|null $options Optional cached plugin options.
     * @return bool
     */
    private function should_map_client_side_filters( $options = null ) {
        return true;
    }

    /**
     * Detect a Core client-side media REST request.
     *
     * @since 9.2.0
     *
     * @return bool
     */
    private function is_client_side_upload_request() {
        if ( !defined( 'REST_REQUEST' ) || !REST_REQUEST ) {
            return false;
        }
        $generate_sub_sizes = null;
        if ( isset( $_POST['generate_sub_sizes'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $generate_sub_sizes = wp_unslash( $_POST['generate_sub_sizes'] );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        } elseif ( isset( $_REQUEST['generate_sub_sizes'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $generate_sub_sizes = wp_unslash( $_REQUEST['generate_sub_sizes'] );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        }
        if ( null !== $generate_sub_sizes && false === rest_sanitize_boolean( $generate_sub_sizes ) ) {
            return true;
        }
        $route = '';
        if ( isset( $_GET['rest_route'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $route = (string) wp_unslash( $_GET['rest_route'] );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        } elseif ( isset( $_SERVER['REQUEST_URI'] ) ) {
            $route = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        }
        if ( '' !== $route && preg_match( '#/media/\\d+/(sideload|finalize)(?:/|\\?|$)#', $route ) ) {
            return true;
        }
        return false;
    }

}
