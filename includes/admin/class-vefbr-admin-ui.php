<?php
/**
 * Shared pieces of the admin screens: the header, the tabs, the tooltips and the form fields.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Admin_UI {

	/**
	 * Prints the opening of a screen: the wrapper, the header and the tabs (real links).
	 *
	 * The caller closes the wrapper with `</div>`. The marker `wp-header-end` comes after the tabs so that
	 * WordPress puts its notices under them.
	 *
	 * @param string                            $title       Title.
	 * @param string                            $description What the screen is for.
	 * @param string                            $icon        Dashicons class.
	 * @param array<string,array<string,mixed>> $tabs        slug => array( label, url, icon, tip ).
	 * @param string                            $active      Active tab.
	 * @param string                            $version     Version of the add-on whose screen this is (shown next to the version of this plugin, which always stays visible).
	 * @return void
	 */
	public static function top( $title, $description, $icon, array $tabs = array(), $active = '', $version = '' ) {
		$has_tabs = count( $tabs ) > 1;

		// When the Pro add-on is active, its version sits next to the plugin version on every screen.
		if ( '' === $version && defined( 'VEFBRPRO_VERSION' ) ) {
			$version = (string) VEFBRPRO_VERSION;
		}
		?>
<div class="wrap vefbr-admin">
	<header class="vefbr-hero<?php echo $has_tabs ? ' vefbr-hero--has-tabs' : ''; ?>">
		<span class="vefbr-hero__logo dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
		<div class="vefbr-hero__text">
			<p class="vefbr-hero__brand"><?php esc_html_e( 'VEFbackupRestore', 'vefbackuprestore' ); ?></p>
			<h1 class="vefbr-hero__title"><?php echo esc_html( $title ); ?></h1>
			<?php if ( '' !== $description ) : ?>
				<p class="vefbr-hero__description"><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
		</div>
		<div class="vefbr-hero__meta">
			<?php if ( '' !== $version ) : ?>
				<span class="vefbr-pill vefbr-pill--addon"><?php echo esc_html( 'Pro v' . $version ); ?></span>
			<?php endif; ?>
			<span class="vefbr-pill">v<?php echo esc_html( VEFBR_VERSION ); ?></span>
		</div>
	</header>
		<?php
		if ( $has_tabs ) {
			echo '<nav class="vefbr-tabs" aria-label="' . esc_attr__( 'Tabs of this page', 'vefbackuprestore' ) . '">';

			foreach ( $tabs as $slug => $tab ) {
				$is_active = (string) $slug === (string) $active;

				printf(
					'<a href="%1$s" class="vefbr-tabs__item%2$s"%3$s%6$s><span class="dashicons %4$s" aria-hidden="true"></span><span class="vefbr-tabs__label">%5$s</span></a>',
					esc_url( $tab['url'] ),
					$is_active ? ' is-active' : '',
					$is_active ? ' aria-current="page"' : '',
					esc_attr( (string) ( $tab['icon'] ?? 'dashicons-admin-generic' ) ),
					esc_html( $tab['label'] ),
					! empty( $tab['tip'] ) ? ' data-vefbr-hint="' . esc_attr( (string) $tab['tip'] ) . '"' : ''
				);
			}

			echo '</nav>';
		}
		?>
	<hr class="wp-header-end" />
		<?php
		VEFBR_Notices::render();
	}

	/**
	 * A tooltip: a small question mark that explains a setting on hover, focus or tap.
	 *
	 * @param string $text Text (plain).
	 * @return string HTML, already escaped.
	 */
	public static function tip( $text ) {
		return sprintf(
			'<span class="vefbr-tip" tabindex="0" role="note" aria-label="%1$s" data-tip="%1$s"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></span>',
			esc_attr( $text )
		);
	}

	/**
	 * Prints a tooltip (see tip()), escaped as it is written.
	 *
	 * @param string $text Text (plain).
	 * @return void
	 */
	public static function print_tip( $text ) {
		echo '<span class="vefbr-tip" tabindex="0" role="note" aria-label="' . esc_attr( $text ) . '" data-tip="' . esc_attr( $text ) . '"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></span>';
	}

	/**
	 * Prints the attribute that gives a tooltip to the element it is put on (a button, a title, a column header, a tab):
	 * the bubble opens on hover and on focus, like the one of a question mark.
	 *
	 * @param string $text Text (plain).
	 * @return void
	 */
	public static function hint( $text ) {
		echo ' data-vefbr-hint="' . esc_attr( (string) $text ) . '"';
	}

	/**
	 * Prints one row of a settings table.
	 *
	 * @param array<string,mixed> $field Field: key, type (check|number|text|textarea|select|time), label, tip, options, min, max, step, unit, placeholder, help, name (override), value (override).
	 * @return void
	 */
	public static function field( array $field ) {
		$key   = (string) $field['key'];
		$name  = isset( $field['name'] ) ? (string) $field['name'] : 'vefbr[' . $key . ']';
		$id    = 'vefbr-f-' . sanitize_key( str_replace( array( '[', ']' ), '-', $name ) );
		$value = array_key_exists( 'value', $field ) ? $field['value'] : VEFBR_Settings::get( $key );
		$type  = (string) ( $field['type'] ?? 'text' );
		?>
	<tr class="vefbr-field"<?php echo isset( $field['row_attr'] ) ? ' ' . wp_kses_post( $field['row_attr'] ) : ''; ?>>
		<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label> <?php
		if ( isset( $field['tip'] ) ) {
			self::print_tip( (string) $field['tip'] );
		}
		?></th>
		<td>
		<?php
		switch ( $type ) {
			case 'check':
				printf(
					'<input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" id="%2$s" name="%1$s" value="1"%3$s /> %4$s</label>',
					esc_attr( $name ),
					esc_attr( $id ),
					checked( ! empty( $value ), true, false ),
					esc_html( (string) ( $field['checkbox_label'] ?? '' ) )
				);
				break;
			case 'number':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="%6$s" class="small-text" /> %7$s',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $field['min'] ?? 0 ) ),
					esc_attr( (string) ( $field['max'] ?? 9999 ) ),
					esc_attr( (string) ( $field['step'] ?? 1 ) ),
					esc_html( (string) ( $field['unit'] ?? '' ) )
				);
				break;
			case 'time':
				printf( '<input type="time" id="%1$s" name="%2$s" value="%3$s" />', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'textarea':
				printf(
					'<textarea id="%1$s" name="%2$s" rows="%3$d" class="large-text code" spellcheck="false">%4$s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					(int) ( $field['rows'] ?? 8 ),
					esc_textarea( (string) $value )
				);
				break;
			case 'select':
				printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );

				foreach ( (array) $field['options'] as $option => $label ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $option ), selected( (string) $value, (string) $option, false ), esc_html( $label ) );
				}

				echo '</select>';
				break;
			default:
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text code" placeholder="%4$s" autocomplete="off" spellcheck="false" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $field['placeholder'] ?? '' ) )
				);
		}

		if ( ! empty( $field['help'] ) ) {
			echo '<p class="description">' . esc_html( $field['help'] ) . '</p>';
		}
		?>
		</td>
	</tr>
		<?php
	}
}
