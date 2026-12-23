<?php

namespace Ariadne\BackupRestore;

/**
 * Reescritura de URLs con datos serializados.
 *
 * No hidra objetos: si un valor serializado contiene objetos se devuelve
 * intacto. Así evitamos ejecutar código de paquetes manipulados.
 */
final class UrlRewriter {

	use Singleton;

	/**
	 * @param mixed $value
	 * @param array $pairs
	 * @return mixed
	 */
	public function replace( $value, array $pairs ) {
		$pairs = $this->normalize( $pairs );
		if ( empty( $pairs ) ) {
			return $value;
		}

		if ( is_string( $value ) && is_serialized( $value ) ) {
			$data = @unserialize( $value, array( 'allowed_classes' => false ) );
			if ( false !== $data || 'b:0;' === $value ) {
				if ( $this->contains_object( $data ) ) {
					return $value;
				}
				return serialize( $this->replace_recursive( $data, $pairs ) );
			}
		}

		if ( is_string( $value ) ) {
			return $this->replace_plain( $value, $pairs );
		}

		return $value;
	}

	/**
	 * Acepta pares en texto "origen|destino" o como arrays from/to.
	 *
	 * @param array $pairs
	 * @return array
	 */
	public function normalize( array $pairs ) {
		$out     = array();
		$seen    = array();
		$addpair = function ( $from, $to ) use ( &$out, &$seen ) {
			if ( '' === $from || '' === $to || $from === $to ) {
				return;
			}
			$key = $from . "\0" . $to;
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;
			$out[]        = array( 'from' => $from, 'to' => $to );
		};

		foreach ( $pairs as $pair ) {
			if ( is_string( $pair ) && false !== strpos( $pair, '|' ) ) {
				$pair = explode( '|', $pair, 2 );
				$pair = array( 'from' => $pair[0], 'to' => $pair[1] );
			}
			if ( ! is_array( $pair ) ) {
				continue;
			}
			$from = rtrim( trim( (string) ( $pair['from'] ?? '' ) ), '/' );
			$to   = rtrim( trim( (string) ( $pair['to'] ?? '' ) ), '/' );
			if ( '' === $from || '' === $to ) {
				continue;
			}
			// Un valor de option puede guardarse con o sin barra final. Si
			// solo se reemplaza una de las formas, la otra sigue apuntando al
			// sitio de origen y WordPress redirige allí. Se añaden las dos.
			$addpair( $from, $to );
			$addpair( $from . '/', $to . '/' );
			// JSON de Gutenberg/Elementor y metadatos guardan las barras
			// escapadas: https:\/\/dominio\/ruta. Se añaden esas variantes.
			$escaped_from = str_replace( '/', '\\/', $from );
			$escaped_to   = str_replace( '/', '\\/', $to );
			if ( $escaped_from !== $from ) {
				$addpair( $escaped_from, $escaped_to );
				$addpair( $escaped_from . '\\/', $escaped_to . '\\/' );
			}
		}

		// Las cadenas más largas primero: si una URL es prefijo de otra
		// (instalación en subcarpeta), hay que reescribir primero la completa.
		usort(
			$out,
			function ( $a, $b ) {
				return strlen( $b['from'] ) - strlen( $a['from'] );
			}
		);

		return $out;
	}

	/**
	 * @param string $value
	 * @param array  $pairs
	 * @return string
	 */
	private function replace_plain( $value, array $pairs ) {
		foreach ( $pairs as $pair ) {
			$value = str_replace( $pair['from'], $pair['to'], $value );
		}
		return $value;
	}

	/**
	 * @param mixed $data
	 * @param array $pairs
	 * @return mixed
	 */
	private function replace_recursive( $data, array $pairs ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = $this->replace_recursive( $value, $pairs );
			}
			return $data;
		}
		if ( is_string( $data ) ) {
			return $this->replace_plain( $data, $pairs );
		}
		return $data;
	}

	/**
	 * @param mixed $data
	 * @return bool
	 */
	private function contains_object( $data ) {
		if ( is_object( $data ) ) {
			return true;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $value ) {
				if ( $this->contains_object( $value ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
