<?php
/**
 * Plugin Name: Mira DB Search & Replace
 * Description: Search and replace strings in the WordPress database. Handles serialized data safely. Supports multisite.
 * Version:     1.0.0
 * License:     GPL2
 * Author:      Custom
 */

defined( 'ABSPATH' ) || exit;

class DB_Search_Replace {

	private static $instance = null;
	const NONCE_ACTION = 'dsr_run';
	const NONCE_FIELD  = 'dsr_nonce';
	const MENU_SLUG    = 'db-search-replace';

	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu',        [ $this, 'add_menu' ] );
		add_action( 'network_admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_post_dsr_run', [ $this, 'handle_post' ] );
	}

	// -------------------------------------------------------------------------
	// Menu
	// -------------------------------------------------------------------------

	public function add_menu() {
		add_management_page(
			'DB Search &amp; Replace',
			'DB Search &amp; Replace',
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_page' ]
		);
	}

	// -------------------------------------------------------------------------
	// Admin page
	// -------------------------------------------------------------------------

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}

		$results = get_transient( 'dsr_results_' . get_current_user_id() );
		if ( false !== $results ) {
			delete_transient( 'dsr_results_' . get_current_user_id() );
		}

		$prev_search  = sanitize_text_field( wp_unslash( $_GET['dsr_search']  ?? '' ) );
		$prev_replace = sanitize_text_field( wp_unslash( $_GET['dsr_replace'] ?? '' ) );
		$dry_run_done = ! empty( $_GET['dsr_dry'] );
		$was_error    = ! empty( $_GET['dsr_error'] );

		$tables = $this->get_tables_for_current_context();
		?>
		<div class="wrap">
			<h1>DB Search &amp; Replace</h1>
			<p style="color:#b32d2e;font-weight:600;">
				&#9888; Always back up your database before running a replacement.
			</p>

			<?php if ( $was_error ) : ?>
				<div class="notice notice-error"><p>Search string cannot be empty.</p></div>
			<?php endif; ?>

			<?php if ( false !== $results ) : ?>
				<?php $this->render_results( $results, $dry_run_done ); ?>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
				<input type="hidden" name="action" value="dsr_run">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dsr_search">Search for</label></th>
						<td>
							<input type="text" id="dsr_search" name="dsr_search"
								class="large-text code"
								value="<?php echo esc_attr( $prev_search ); ?>"
								placeholder="https://old-domain.com"
								required>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dsr_replace">Replace with</label></th>
						<td>
							<input type="text" id="dsr_replace" name="dsr_replace"
								class="large-text code"
								value="<?php echo esc_attr( $prev_replace ); ?>"
								placeholder="https://new-domain.com">
							<p class="description">Leave blank to delete all occurrences of the search string.</p>
						</td>
					</tr>

					<?php if ( is_multisite() ) : ?>
					<tr>
						<th scope="row">Scope</th>
						<td>
							<fieldset>
								<label>
									<input type="radio" name="dsr_scope" value="current" checked>
									Current site only
								</label><br>
								<label>
									<input type="radio" name="dsr_scope" value="all">
									All sites in this network
								</label>
							</fieldset>
							<p class="description">When "All sites" is selected, every table for every site is searched regardless of the table selection below.</p>
						</td>
					</tr>
					<?php endif; ?>

					<tr>
						<th scope="row">Tables</th>
						<td>
							<label style="display:block;margin-bottom:6px;">
								<input type="checkbox" id="dsr_check_all" checked>
								<strong>Select / deselect all</strong>
							</label>
							<div style="max-height:220px;overflow-y:auto;border:1px solid #c3c4c7;padding:8px 12px;background:#fff;border-radius:3px;">
								<?php foreach ( $tables as $table ) : ?>
								<label style="display:block;line-height:1.8;">
									<input type="checkbox" name="dsr_tables[]"
										value="<?php echo esc_attr( $table ); ?>" checked>
									<code style="font-size:12px;"><?php echo esc_html( $table ); ?></code>
								</label>
								<?php endforeach; ?>
							</div>
						</td>
					</tr>

				</table>

				<p>
					<button type="submit" name="dsr_action" value="preview"
						class="button button-secondary button-large">
						&#128269; Preview (dry run)
					</button>
					&nbsp;
					<button type="submit" name="dsr_action" value="run"
						class="button button-primary button-large"
						onclick="return confirm('This will modify the database. Are you sure?');">
						Run Search &amp; Replace
					</button>
				</p>
			</form>
		</div>

		<script>
		(function () {
			var checkAll = document.getElementById('dsr_check_all');
			if ( ! checkAll ) return;
			checkAll.addEventListener('change', function () {
				document.querySelectorAll('input[name="dsr_tables[]"]').forEach(function (cb) {
					cb.checked = checkAll.checked;
				});
			});
		}());
		</script>
		<?php
	}

	private function render_results( $results, $dry_run ) {
		$total_rows   = array_sum( array_column( $results, 'rows' ) );
		$total_tables = count( $results );
		$verb         = $dry_run ? 'would be changed' : 'changed';
		?>
		<div class="notice notice-<?php echo $dry_run ? 'warning' : 'success'; ?> is-dismissible">
			<p>
				<?php if ( $dry_run ) : ?>
					<strong>Dry run complete.</strong>
					Found <strong><?php echo esc_html( number_format( $total_rows ) ); ?></strong>
					row(s) across <strong><?php echo esc_html( $total_tables ); ?></strong> table(s) that <?php echo $verb; ?>.
					No data was modified.
				<?php else : ?>
					<strong>Done.</strong>
					Updated <strong><?php echo esc_html( number_format( $total_rows ) ); ?></strong>
					row(s) across <strong><?php echo esc_html( $total_tables ); ?></strong> table(s).
				<?php endif; ?>
			</p>
		</div>

		<?php if ( ! empty( $results ) ) : ?>
		<table class="widefat striped" style="margin-bottom:20px;">
			<thead>
				<tr>
					<th>Table</th>
					<th>Rows <?php echo esc_html( $verb ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row['table'] ); ?></code></td>
					<td><?php echo esc_html( number_format( $row['rows'] ) ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
		<?php
	}

	// -------------------------------------------------------------------------
	// POST handler
	// -------------------------------------------------------------------------

	public function handle_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$search         = wp_unslash( $_POST['dsr_search']  ?? '' );
		$replace        = wp_unslash( $_POST['dsr_replace'] ?? '' );
		$dry_run        = ( 'preview' === ( $_POST['dsr_action'] ?? 'run' ) );
		$scope          = sanitize_key( $_POST['dsr_scope'] ?? 'current' );
		$selected_tables = array_map( 'sanitize_text_field', (array) ( $_POST['dsr_tables'] ?? [] ) );

		$base_url = is_network_admin()
			? network_admin_url( 'tools.php' )
			: admin_url( 'tools.php' );

		if ( '' === $search ) {
			wp_safe_redirect( add_query_arg( [ 'page' => self::MENU_SLUG, 'dsr_error' => 1 ], $base_url ) );
			exit;
		}

		$results = $this->run( $search, $replace, $selected_tables, $dry_run, $scope );

		set_transient( 'dsr_results_' . get_current_user_id(), $results, 120 );

		wp_safe_redirect( add_query_arg( [
			'page'        => self::MENU_SLUG,
			'dsr_done'    => 1,
			'dsr_dry'     => $dry_run ? 1 : 0,
			'dsr_search'  => rawurlencode( $search ),
			'dsr_replace' => rawurlencode( $replace ),
		], $base_url ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Core replacement logic
	// -------------------------------------------------------------------------

	private function run( $search, $replace, $selected_tables, $dry_run, $scope ) {
		global $wpdb;

		$results  = [];
		$blog_ids = [];

		if ( is_multisite() && 'all' === $scope ) {
			$blog_ids = $wpdb->get_col(
				"SELECT blog_id FROM {$wpdb->blogs}
				 WHERE archived = '0' AND spam = '0' AND deleted = '0'
				 ORDER BY blog_id ASC"
			);
		} else {
			$blog_ids = [ get_current_blog_id() ];
		}

		foreach ( $blog_ids as $blog_id ) {
			if ( is_multisite() ) {
				switch_to_blog( (int) $blog_id );
			}

			// Determine which tables to search.
			if ( is_multisite() && 'all' === $scope ) {
				// All-sites mode: every table for this blog (after switch_to_blog).
				$tables_to_search = $wpdb->get_col( 'SHOW TABLES' );
			} else {
				$tables_to_search = empty( $selected_tables )
					? $wpdb->get_col( 'SHOW TABLES' )
					: $selected_tables;

				// Current-site mode: restrict to tables belonging to this blog's prefix.
				if ( is_multisite() ) {
					$prefix           = $wpdb->get_blog_prefix( (int) $blog_id );
					$tables_to_search = array_values( array_filter(
						$tables_to_search,
						fn( $t ) => str_starts_with( $t, $prefix )
					) );
				}
			}

			foreach ( $tables_to_search as $table ) {
				$result = $this->process_table( $table, $search, $replace, $dry_run );
				if ( $result ) {
					$results[] = $result;
				}
			}

			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		return $results;
	}

	private function process_table( $table, $search, $replace, $dry_run ) {
		global $wpdb;

		// Validate table exists and get column info.
		$col_info = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore
		if ( empty( $col_info ) ) {
			return null;
		}

		$primary_key = null;
		$text_cols   = [];

		foreach ( $col_info as $col ) {
			if ( 'PRI' === $col->Key && null === $primary_key ) {
				$primary_key = $col->Field;
			}
			// Only process text-like columns.
			if ( preg_match( '/char|text|blob|mediumtext|longtext|enum|set/i', $col->Type ) ) {
				$text_cols[] = $col->Field;
			}
		}

		if ( null === $primary_key || empty( $text_cols ) ) {
			return null;
		}

		$changed_rows = 0;
		$batch_size   = 500;
		$offset       = 0;

		$cols_sql = implode( ', ', array_map( fn( $c ) => "`{$c}`", array_merge( [ $primary_key ], $text_cols ) ) );

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$cols_sql} FROM `{$table}` LIMIT %d OFFSET %d",
					$batch_size,
					$offset
				),
				ARRAY_A
			);

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$updated = [];

				foreach ( $text_cols as $col ) {
					$original = $row[ $col ];
					if ( null === $original || '' === $original ) {
						continue;
					}

					$new_value = $this->deep_replace( $search, $replace, $original );

					if ( $new_value !== $original ) {
						$updated[ $col ] = $new_value;
					}
				}

				if ( ! empty( $updated ) ) {
					$changed_rows++;
					if ( ! $dry_run ) {
						$wpdb->update( $table, $updated, [ $primary_key => $row[ $primary_key ] ] );
					}
				}
			}

			$offset += $batch_size;
		} while ( count( $rows ) === $batch_size );

		if ( $changed_rows > 0 ) {
			return [
				'table' => $table,
				'rows'  => $changed_rows,
			];
		}

		return null;
	}

	/**
	 * Replace $search with $replace in $data, recursing through serialized
	 * strings, arrays, and objects.
	 */
	private function deep_replace( $search, $replace, $data ) {
		if ( is_string( $data ) ) {
			if ( $this->is_serialized( $data ) ) {
				$unserialized = @unserialize( $data ); // phpcs:ignore
				if ( false !== $unserialized || 'b:0;' === trim( $data ) ) {
					$new = $this->deep_replace( $search, $replace, $unserialized );
					return serialize( $new );
				}
			}
			return str_replace( $search, $replace, $data );
		}

		if ( is_array( $data ) ) {
			$new = [];
			foreach ( $data as $k => $v ) {
				$new_key      = is_string( $k ) ? str_replace( $search, $replace, $k ) : $k;
				$new[ $new_key ] = $this->deep_replace( $search, $replace, $v );
			}
			return $new;
		}

		if ( is_object( $data ) ) {
			// __PHP_Incomplete_Class objects can't have properties set on them in PHP 8.
			if ( $data instanceof __PHP_Incomplete_Class ) {
				return $data;
			}
			$vars = get_object_vars( $data );
			foreach ( $vars as $k => $v ) {
				$data->{ $k } = $this->deep_replace( $search, $replace, $v );
			}
			return $data;
		}

		return $data;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function get_tables_for_current_context() {
		global $wpdb;
		if ( is_multisite() && ! is_network_admin() ) {
			$prefix = $wpdb->get_blog_prefix( get_current_blog_id() );
			$like   = $wpdb->esc_like( $prefix ) . '%';
			return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		}
		return $wpdb->get_col( 'SHOW TABLES' );
	}

	/**
	 * Mirrors WordPress core's is_serialized() without requiring it to be loaded.
	 */
	private function is_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 ) {
			return false;
		}
		if ( ':' !== $data[1] ) {
			return false;
		}
		$lastc = substr( $data, -1 );
		if ( ';' !== $lastc && '}' !== $lastc ) {
			return false;
		}
		$token = $data[0];
		switch ( $token ) {
			case 's':
				if ( '"' !== substr( $data, -2, 1 ) ) {
					return false;
				}
				// fall through
			case 'a':
			case 'O':
				return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
			case 'b':
			case 'i':
			case 'd':
				return (bool) preg_match( "/^{$token}:[0-9.E+\-]+;$/", $data );
		}
		return false;
	}
}

DB_Search_Replace::init();
