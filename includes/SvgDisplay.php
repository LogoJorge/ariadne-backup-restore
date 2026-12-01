<?php

namespace Ariadne\BackupRestore;

/**
 * Visualización de archivos SVG que ya existen en uploads.
 *
 * Este módulo no añade tipos MIME, no permite subir SVG y no sanea archivos.
 * Solo entrega dimensiones reales a WordPress cuando el adjunto SVG no tiene
 * metadatos de imagen, para que la biblioteca y las entradas lo muestren con
 * su tamaño correcto en lugar de 1x1.
 */
final class SvgDisplay {

	use Singleton;

	/**
	 * @return void
	 */
	public function register() {
		add_filter( 'image_downsize', array( $this, 'downsize' ), 10, 3 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'prepare_for_js' ), 10, 2 );
	}

	/**
	 * Entrega la URL original y las dimensiones del SVG cuando WordPress no
	 * puede calcularlas por sí mismo.
	 *
	 * @param bool|array   $out
	 * @param int          $attachment_id
	 * @param string|array $size
	 * @return bool|array
	 */
	public function downsize( $out, $attachment_id, $size ) {
		if ( $out || ! $this->is_svg_attachment( (int) $attachment_id ) ) {
			return $out;
		}

		$dimensions = $this->dimensions( (int) $attachment_id );
		if ( null === $dimensions ) {
			return $out;
		}

		$url = wp_get_attachment_url( (int) $attachment_id );
		if ( ! $url ) {
			return $out;
		}

		list( $width, $height ) = image_constrain_size_for_editor( $dimensions[0], $dimensions[1], $size );

		return array( $url, (int) $width, (int) $height, false );
	}

	/**
	 * Completa el tamaño «full» en la biblioteca de medios para que el modal
	 * tenga dimensiones aunque no haya metadatos guardados.
	 *
	 * @param array      $response
	 * @param \WP_Post   $attachment
	 * @return array
	 */
	public function prepare_for_js( $response, $attachment ) {
		if ( ! is_array( $response ) || empty( $response['mime'] ) || ! $this->is_svg_mime( (string) $response['mime'] ) ) {
			return $response;
		}

		$dimensions = $this->dimensions( (int) $attachment->ID );
		if ( null === $dimensions ) {
			return $response;
		}

		$response['width']  = $dimensions[0];
		$response['height'] = $dimensions[1];

		if ( ! isset( $response['sizes'] ) || ! is_array( $response['sizes'] ) ) {
			$response['sizes'] = array();
		}
		if ( ! isset( $response['sizes']['full'] ) || ! is_array( $response['sizes']['full'] ) ) {
			$response['sizes']['full'] = array();
		}

		$response['sizes']['full']['url']         = isset( $response['url'] ) ? $response['url'] : wp_get_attachment_url( (int) $attachment->ID );
		$response['sizes']['full']['width']       = $dimensions[0];
		$response['sizes']['full']['height']      = $dimensions[1];
		$response['sizes']['full']['orientation'] = $dimensions[1] > $dimensions[0] ? 'portrait' : 'landscape';

		return $response;
	}

	/**
	 * @param int $attachment_id
	 * @return bool
	 */
	private function is_svg_attachment( $attachment_id ) {
		if ( $attachment_id <= 0 ) {
			return false;
		}

		$mime = get_post_mime_type( $attachment_id );
		return is_string( $mime ) && $this->is_svg_mime( $mime );
	}

	/**
	 * @param string $mime
	 * @return bool
	 */
	private function is_svg_mime( $mime ) {
		return 0 === strpos( strtolower( trim( $mime ) ), 'image/svg' );
	}

	/**
	 * Lee width/height (o viewBox) del propio SVG, sin modificarlo.
	 *
	 * @param int $attachment_id
	 * @return array|null [ancho, alto]
	 */
	private function dimensions( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! is_readable( $file ) ) {
			return null;
		}

		$extension = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'svg', 'svgz' ), true ) ) {
			return null;
		}

		$contents = @file_get_contents( $file, false, null, 0, 131072 );
		if ( ! is_string( $contents ) || '' === $contents ) {
			return null;
		}

		if ( 'svgz' === $extension && function_exists( 'gzdecode' ) ) {
			$decoded = @gzdecode( $contents );
			if ( is_string( $decoded ) && '' !== $decoded ) {
				$contents = $decoded;
			}
		}

		if ( ! preg_match( '/<svg\b[^>]*>/i', $contents, $matches ) ) {
			return null;
		}

		$tag    = $matches[0];
		$width  = $this->attribute_number( $tag, 'width' );
		$height = $this->attribute_number( $tag, 'height' );

		if ( $width <= 0 || $height <= 0 ) {
			if ( preg_match( '/\bviewBox\s*=\s*["\']\s*([-0-9.]+)[\s,]+([-0-9.]+)[\s,]+([-0-9.]+)[\s,]+([-0-9.]+)/i', $tag, $viewbox ) ) {
				$view_width  = abs( (float) $viewbox[3] );
				$view_height = abs( (float) $viewbox[4] );
				if ( $view_width > 0 && $view_height > 0 ) {
					if ( $width <= 0 && $height > 0 ) {
						$width = $height * $view_width / $view_height;
					} elseif ( $height <= 0 && $width > 0 ) {
						$height = $width * $view_height / $view_width;
					} else {
						$width  = $view_width;
						$height = $view_height;
					}
				}
			}
		}

		if ( $width <= 0 || $height <= 0 ) {
			return null;
		}

		return array(
			$this->clamp_dimension( $width ),
			$this->clamp_dimension( $height ),
		);
	}

	/**
	 * @param string $tag
	 * @param string $attribute
	 * @return float
	 */
	private function attribute_number( $tag, $attribute ) {
		$pattern = '/\b' . preg_quote( $attribute, '/' ) . '\s*=\s*["\']\s*([0-9]*\.?[0-9]+)/i';
		if ( ! preg_match( $pattern, $tag, $matches ) ) {
			return 0;
		}
		return (float) $matches[1];
	}

	/**
	 * @param float $value
	 * @return int
	 */
	private function clamp_dimension( $value ) {
		return (int) round( min( max( (float) $value, 1 ), 100000 ) );
	}
}
