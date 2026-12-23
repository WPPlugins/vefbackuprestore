<?php
/**
 * Writes the database as an SQL file, in small resumable batches, without any external program.
 *
 * The file is a gzip stream. Each step appends one gzip member and records the size of the file when it
 * ends; the next step first cuts the file back to that size, so what a crashed step left behind is
 * discarded. A table is read with a "keyset" (WHERE primary key > last value ORDER BY primary key LIMIT n),
 * which stays fast on tables with millions of rows, or with LIMIT/OFFSET when the table has no primary key.
 * Binary columns are written in hexadecimal, generated columns are skipped, views are written last.
 * Triggers, stored routines and events are not part of a WordPress database and are not saved.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming and resumable gzip writer.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a dump reads whole tables; identifiers are quoted by quote_identifier() and values by quote().

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

final class VEFBR_DB_Dumper {

	/**
	 * Rows read by the first batch of a table.
	 */
	const FIRST_BATCH = 200;

	/**
	 * Largest number of rows in one INSERT.
	 */
	const MAX_BATCH = 2000;

	/**
	 * Size above which a statement is considered large and the next batch is halved.
	 */
	const BIG_STATEMENT = 1048576;

	/**
	 * Bytes read from the server before a batch is cut short.
	 */
	const READ_CAP = 4194304;

	/**
	 * Whether the last read reached the end of the table.
	 *
	 * @var bool
	 */
	private $ended = false;

	/**
	 * Bytes read from the server before a batch is cut short (lower on gentle profiles).
	 *
	 * @var int
	 */
	private $read_cap = self::READ_CAP;

	/**
	 * Absolute path of the .sql.gz file.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * Gzip handle of the current step.
	 *
	 * @var resource|null
	 */
	private $gz = null;

	/**
	 * Bytes of SQL (before compression) written by the current step.
	 *
	 * @var int
	 */
	private $raw = 0;

	/**
	 * Whether the values are escaped by the database driver (character sets in which a backslash can be
	 * the second byte of a character).
	 *
	 * @var bool
	 */
	private $native_escape = false;

	/**
	 * Constructor.
	 *
	 * @param string $file Absolute path of the .sql.gz file.
	 */
	public function __construct( $file ) {
		global $wpdb;

		$this->file          = $file;
		$charset             = strtolower( (string) $wpdb->charset );
		$this->native_escape = '' !== $charset && ! in_array( $charset, array( 'utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'ascii' ), true );
	}

	/**
	 * Tables to save.
	 *
	 * @param bool $all True for every table of the database, false for the tables of this WordPress
	 *                  (the ones that start with the table prefix).
	 * @return array<int,array{n:string,v:int,r:int}> Name, view flag, estimated number of rows.
	 * @throws RuntimeException When the operation cannot continue.
	 */
	public static function list_tables( $all ) {
		global $wpdb;

		$rows = $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A );

		if ( ! is_array( $rows ) ) {
			throw new RuntimeException( 'Cannot list the tables: ' . $wpdb->last_error );
		}

		$tables = array();
		$views  = array();

		foreach ( $rows as $row ) {
			$name = (string) $row['Name'];

			if ( ! $all && 0 !== strpos( $name, $wpdb->base_prefix ) ) {
				continue;
			}

			$is_view = null === $row['Engine'] && isset( $row['Comment'] ) && 'VIEW' === $row['Comment'];
			$item    = array(
				'n' => $name,
				'v' => $is_view ? 1 : 0,
				'r' => (int) $row['Rows'],
			);

			if ( $is_view ) {
				$views[] = $item;
			} else {
				$tables[] = $item;
			}
		}

		return array_merge( $tables, $views );
	}

	/**
	 * Runs one step.
	 *
	 * @param array<string,mixed> $db       Dump state (see VEFBR_Job::init_db()); updated in place.
	 * @param float               $deadline Time (microtime) after which the step must stop.
	 * @return bool True when the whole database is written.
	 * @throws RuntimeException When the database or the file cannot be read or written.
	 */
	public function step( array &$db, $deadline ) {
		global $wpdb;

		$this->open( (int) $db['size'] );
		$this->read_cap = isset( $db['read_cap'] ) ? max( 262144, (int) $db['read_cap'] ) : self::READ_CAP;

		$previous_zone = $wpdb->get_var( 'SELECT @@session.time_zone' );
		$suppress      = $wpdb->suppress_errors( true );

		try {
			self::set_session_zone( '+00:00' );

			if ( empty( $db['started'] ) ) {
				$this->write( $this->header() );
				$db['started'] = 1;
			}

			$count = count( $db['tables'] );

			while ( $db['ti'] < $count ) {
				$table = $db['tables'][ $db['ti'] ];

				if ( ! empty( $table['v'] ) ) {
					$this->write_view( $table['n'] );
					++$db['ti'];
					continue;
				}

				if ( empty( $db['cur'] ) ) {
					$db['cur'] = $this->begin_table( $table['n'] );
				}

				$finished = $this->copy_rows( $table['n'], $db, $deadline );

				if ( $finished ) {
					$db['tables'][ $db['ti'] ]['w'] = (int) $db['cur']['rows'];
					$db['rows']                    += (int) $db['cur']['rows'];
					$db['cur']                      = array();
					++$db['ti'];
				}

				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}

			$done = $db['ti'] >= $count;

			if ( $done ) {
				$this->write( $this->footer() );
			}
		} finally {
			if ( is_string( $previous_zone ) && '' !== $previous_zone ) {
				self::set_session_zone( $previous_zone );
			}

			$wpdb->suppress_errors( $suppress );
			$this->close();
		}

		clearstatcache( true, $this->file );
		$db['size'] = (int) filesize( $this->file );
		$db['raw']  = (int) $db['raw'] + $this->raw;

		return $done;
	}

	/**
	 * Sets the time zone of the database session: the dump is written in UTC, then the previous zone is put back.
	 *
	 * @param string $zone Offset such as "+00:00", or a named zone as read from the session.
	 * @return void
	 */
	private static function set_session_zone( $zone ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $zone ) );
	}

	/**
	 * Opens the file for appending, after cutting it back to the size recorded by the previous step.
	 *
	 * @param int $size Size to keep.
	 * @return void
	 * @throws RuntimeException When the file cannot be opened.
	 */
	private function open( $size ) {
		if ( is_file( $this->file ) && filesize( $this->file ) > $size ) {
			$handle = fopen( $this->file, 'r+b' );

			if ( false === $handle || ! ftruncate( $handle, $size ) ) {
				throw new RuntimeException( 'Cannot cut the SQL file back to its last good size.' );
			}

			fclose( $handle );
		}

		$this->gz  = gzopen( $this->file, 'ab6' );
		$this->raw = 0;

		if ( false === $this->gz ) {
			throw new RuntimeException( 'Cannot open the SQL file for writing.' );
		}
	}

	/**
	 * Closes the file.
	 *
	 * @return void
	 */
	private function close() {
		if ( is_resource( $this->gz ) ) {
			gzclose( $this->gz );
		}

		$this->gz = null;
	}

	/**
	 * Appends text to the file.
	 *
	 * @param string $sql SQL text.
	 * @return void
	 * @throws RuntimeException When the write fails (disk full).
	 */
	private function write( $sql ) {
		$length = strlen( $sql );

		if ( 0 === $length ) {
			return;
		}

		if ( gzwrite( $this->gz, $sql ) !== $length ) {
			throw new RuntimeException( 'Cannot write to the SQL file (is the disk full?).' );
		}

		$this->raw += $length;
	}

	/**
	 * Comment block and session settings at the top of the file.
	 *
	 * @return string
	 */
	private function header() {
		global $wpdb, $wp_version;

		$charset = '' !== (string) $wpdb->charset ? $wpdb->charset : 'utf8mb4';

		return "-- VEFbackupRestore SQL dump\n"
			. '-- Plugin ' . VEFBR_VERSION . ' - WordPress ' . $wp_version . ' - PHP ' . PHP_VERSION . "\n"
			. '-- Database server ' . $wpdb->db_version() . "\n"
			. '-- Created ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n\n"
			. 'SET NAMES ' . preg_replace( '/[^a-z0-9_]/i', '', $charset ) . ";\n"
			. "SET time_zone = '+00:00';\n"
			. "SET foreign_key_checks = 0;\n"
			. "SET unique_checks = 0;\n"
			. "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
	}

	/**
	 * End of the file; the last line is the marker that tells a complete file from a truncated one.
	 *
	 * @return string
	 */
	private function footer() {
		return "\nSET foreign_key_checks = 1;\nSET unique_checks = 1;\n-- Dump completed " . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
	}

	/**
	 * Writes the statements that recreate a view.
	 *
	 * @param string $name View name.
	 * @return void
	 * @throws RuntimeException When the definition cannot be read.
	 */
	private function write_view( $name ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE VIEW %i', $name ), ARRAY_N );

		if ( ! is_array( $row ) || ! isset( $row[1] ) ) {
			throw new RuntimeException( 'Cannot read the definition of the view ' . $name . ': ' . $wpdb->last_error );
		}

		$create = preg_replace( '/\sDEFINER=`[^`]*`@`[^`]*`/', '', (string) $row[1] );

		$this->write( '-- View ' . $name . "\nDROP VIEW IF EXISTS " . self::quote_identifier( $name ) . ";\n" . $create . ";\n\n" );
	}

	/**
	 * Writes the structure of a table and prepares the reading of its rows.
	 *
	 * @param string $name Table name.
	 * @return array<string,mixed> Reading state of the table.
	 * @throws RuntimeException When the structure cannot be read.
	 */
	private function begin_table( $name ) {
		global $wpdb;

		$quoted = self::quote_identifier( $name );
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $name ), ARRAY_N );

		if ( ! is_array( $create ) || ! isset( $create[1] ) ) {
			throw new RuntimeException( 'Cannot read the structure of the table ' . $name . ': ' . $wpdb->last_error );
		}

		$fields = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $name ), ARRAY_A );

		if ( ! is_array( $fields ) || empty( $fields ) ) {
			throw new RuntimeException( 'Cannot read the columns of the table ' . $name . ': ' . $wpdb->last_error );
		}

		$columns = array();

		foreach ( $fields as $field ) {
			$extra = strtoupper( (string) $field['Extra'] );

			if ( str_contains( $extra, 'GENERATED' ) || str_contains( $extra, 'VIRTUAL' ) || str_contains( $extra, 'PERSISTENT' ) ) {
				continue;
			}

			$type      = strtolower( (string) $field['Type'] );
			$columns[] = array(
				'n' => (string) $field['Field'],
				'k' => self::column_kind( $type ),
			);
		}

		$pk_rows = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $name, 'PRIMARY' ), ARRAY_A );
		$pk      = array();

		if ( is_array( $pk_rows ) ) {
			usort(
				$pk_rows,
				static function ( $a, $b ) {
					return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'];
				}
			);

			foreach ( $pk_rows as $key ) {
				$pk[] = (string) $key['Column_name'];
			}
		}

		$kinds = array();

		foreach ( $columns as $column ) {
			$kinds[ $column['n'] ] = $column['k'];
		}

		// A keyset needs a primary key made of columns that can be compared as text or numbers.
		$keyset = ! empty( $pk );

		foreach ( $pk as $pk_column ) {
			if ( ! isset( $kinds[ $pk_column ] ) || 'b' === $kinds[ $pk_column ] ) {
				$keyset = false;
			}
		}

		$this->write( '-- Table ' . $name . "\nDROP TABLE IF EXISTS " . $quoted . ";\n" . $create[1] . ";\n\n" );

		return array(
			'cols'   => $columns,
			'pk'     => $pk,
			'keyset' => $keyset,
			'last'   => array(),
			'offset' => 0,
			'rows'   => 0,
			'batch'  => self::FIRST_BATCH,
		);
	}

	/**
	 * Kind of a column from its SQL type: "n" number, "b" binary, "s" text or anything else.
	 *
	 * @param string $type Lower-case type as shown by SHOW COLUMNS (for instance "bigint(20) unsigned").
	 * @return string
	 */
	private static function column_kind( $type ) {
		$word = (string) preg_replace( '/[^a-z].*$/', '', $type );

		if ( in_array( $word, array( 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real' ), true ) ) {
			return 'n';
		}

		if ( in_array( $word, array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection' ), true ) ) {
			return 'b';
		}

		return 's';
	}

	/**
	 * Reads batches of rows and writes them as INSERT statements until the table ends or time runs out.
	 *
	 * @param string              $name     Table name.
	 * @param array<string,mixed> $db       Dump state.
	 * @param float               $deadline Time limit.
	 * @return bool True when the table is finished.
	 * @throws RuntimeException On a database error.
	 */
	private function copy_rows( $name, array &$db, $deadline ) {
		global $wpdb;

		$cur    = &$db['cur'];
		$quoted = self::quote_identifier( $name );

		$names = array();
		$kinds = array();

		foreach ( $cur['cols'] as $column ) {
			$names[]                = self::quote_identifier( $column['n'] );
			$kinds[ $column['n'] ] = $column['k'];
		}

		$list = implode( ', ', $names );

		// Rows of this plugin that must never travel in a backup: the lock and the running-backup markers (a
		// restored copy would think a backup is running), the cached access tokens and requests in progress
		// (transients), and the connections to the online storage (credentials are never copied into a backup;
		// a restore keeps the ones of the site it runs on).
		$skip_column = '';
		$skip_like   = array();
		$prefix      = preg_quote( $wpdb->base_prefix, '/' );

		if ( 1 === preg_match( '/^' . $prefix . '(\d+_)?options$/', $name ) ) {
			$skip_column = 'option_name';
			$skip_like   = array( '_transient_vefbr_', '_transient_timeout_vefbr_' );
		} elseif ( $name === $wpdb->base_prefix . 'sitemeta' ) {
			$skip_column = 'meta_key';
			$skip_like   = array( '_site_transient_vefbr_', '_site_transient_timeout_vefbr_' );
		}

		while ( true ) {
			$cur['batch'] = min( (int) $cur['batch'], isset( $db['max_batch'] ) ? max( 10, (int) $db['max_batch'] ) : self::MAX_BATCH );
			$requested    = (int) $cur['batch'];

			// The statement is assembled from fixed SQL and from pieces that each went through
			// $wpdb->prepare(): every table name, column name and value is bound by a placeholder.
			$select = array();

			foreach ( $cur['cols'] as $column ) {
				if ( 'b' === $column['k'] ) {
					$select[] = $wpdb->prepare( 'HEX(%i)', $column['n'] );
				} else {
					$select[] = $wpdb->prepare( '%i', $column['n'] );
				}
			}

			$conditions   = array();
			$conditions[] = $wpdb->prepare( '%d = %d', 1, 1 );

			if ( '' !== $skip_column ) {
				$conditions[] = $wpdb->prepare( '%i NOT IN (%s, %s, %s, %s, %s, %s, %s, %s)', $skip_column, 'vefbr_lock', 'vefbr_current', 'vefbr_cancel', 'vefbr_google', 'vefbr_dropbox', 'vefbr_webdav', 'vefbr_sftp', 'vefbr_crypto' );

				foreach ( $skip_like as $like_prefix ) {
					$conditions[] = $wpdb->prepare( '%i NOT LIKE %s', $skip_column, $wpdb->esc_like( $like_prefix ) . '%' );
				}
			}

			$after = array();

			if ( $cur['keyset'] && ! empty( $cur['last'] ) ) {
				// Rows after the last one read; a composite key is compared as a row. The values read from the
				// database go back into the statement as bound values, never as text glued to the SQL.
				$key_names  = array();
				$key_values = array();

				foreach ( $cur['pk'] as $i => $pk_column ) {
					$value       = (string) $cur['last'][ $i ];
					$key_names[] = $wpdb->prepare( '%i', $pk_column );

					if ( 'n' === $kinds[ $pk_column ] && 1 === preg_match( '/^-?\d+$/', $value ) && (string) (int) $value === $value ) {
						// A whole number that fits in a PHP integer: exact, and the index stays usable.
						$key_values[] = $wpdb->prepare( '%d', (int) $value );
					} elseif ( 'n' === $kinds[ $pk_column ] && 1 === preg_match( '/^-?\d+(\.\d+)?$/', $value ) ) {
						// A bigger or fractional number: the database converts the text, so every digit is kept.
						$key_values[] = $wpdb->prepare( 'CAST(%s AS DECIMAL(65,30))', $value );
					} else {
						$key_values[] = $wpdb->prepare( '%s', $value );
					}
				}

				$after = array( ' AND (', implode( ', ', $key_names ), ') > (', implode( ', ', $key_values ), ')' );
			}

			if ( $cur['keyset'] ) {
				$order = array();

				foreach ( $cur['pk'] as $pk_column ) {
					$order[] = $wpdb->prepare( '%i', $pk_column );
				}

				$tail = ' ORDER BY ' . implode( ', ', $order ) . $wpdb->prepare( ' LIMIT %d', (int) $cur['batch'] );
			} else {
				$tail = $wpdb->prepare( ' LIMIT %d OFFSET %d', (int) $cur['batch'], (int) $cur['offset'] );
			}

			$sql = 'SELECT ' . implode( ', ', $select ) . $wpdb->prepare( ' FROM %i', $name ) . ' WHERE ' . implode( ' AND ', $conditions ) . implode( '', $after ) . $tail;

			if ( $wpdb->dbh instanceof mysqli ) {
				$read = $this->read_rows( $sql, $requested, $name );
			} else {
				// A database layer that is not mysqli (a drop-in): the plain WordPress call, whole batch in memory.
				$read = $this->plain_rows( $wpdb->get_results( $sql, ARRAY_N ), $requested, $name );
			}

			$rows = $read['rows'];

			if ( empty( $rows ) ) {
				return true;
			}

			$count = count( $rows );

			// One INSERT per megabyte or so: a statement bigger than the server's max_allowed_packet cannot be
			// imported, and the importer must hold it in memory.
			$values = array();
			$bytes  = 0;
			$last   = 0;

			foreach ( $rows as $i => $row ) {
				$cells = array();

				foreach ( $cur['cols'] as $c => $column ) {
					$cells[] = $this->format_value( $row[ $c ], $column['k'] );
				}

				$tuple    = '(' . implode( ',', $cells ) . ')';
				$values[] = $tuple;
				$bytes   += strlen( $tuple );
				$last     = max( $last, strlen( $tuple ) );

				if ( $bytes >= self::BIG_STATEMENT || $i === $count - 1 ) {
					$this->write( 'INSERT INTO ' . $quoted . ' (' . $list . ') VALUES ' . implode( ",\n", $values ) . ";\n" );
					$values = array();
					$bytes  = 0;
				}
			}

			$cur['rows']   += $count;
			$cur['offset'] += $count;

			if ( $cur['keyset'] ) {
				$cur['last'] = $this->primary_key_values( $cur, $rows[ $count - 1 ] );
			}

			unset( $rows, $read );

			// Adapt the batch to the size of the rows: big rows (long posts, serialized options) get small batches.
			if ( $count < $requested && ! $this->ended ) {
				// Cut short by the read cap: ask for about as many rows next time.
				$cur['batch'] = max( 1, $count );
			} elseif ( $last > self::BIG_STATEMENT / 4 ) {
				$cur['batch'] = max( 1, (int) floor( $cur['batch'] / 2 ) );
			} elseif ( $last < self::BIG_STATEMENT / 64 && $count >= $requested ) {
				$cur['batch'] = min( isset( $db['max_batch'] ) ? max( 10, (int) $db['max_batch'] ) : self::MAX_BATCH, $cur['batch'] * 2 );
			}

			if ( $this->ended ) {
				// Fewer rows than asked, and the server had no more: the end of the table.
				return true;
			}

			if ( microtime( true ) >= $deadline ) {
				return false;
			}
		}
	}

	/**
	 * Reads up to $limit rows, one at a time from the server, and stops early once about 4 MiB were read, so
	 * a table of very big rows never fills the memory. Sets $this->ended when the server had no more rows.
	 *
	 * @param string $sql   SELECT statement, already prepared and limited.
	 * @param int    $limit Rows asked.
	 * @param string $table Table name (for the message of an error).
	 * @return array{rows: array<int,array<int,mixed>>}
	 * @throws RuntimeException When the query fails.
	 */
	private function read_rows( $sql, $limit, $table ) {
		global $wpdb;

		$this->ended = false;
		$rows        = array();
		$size        = 0;

		// The statement is sent to the driver without going through $wpdb->query(), which would remove the
		// escape that prepare() puts on a literal percent sign (the LIKE patterns, a value that holds one).
		$sql = $wpdb->remove_placeholder_escape( $sql );

		if ( ! $wpdb->dbh->real_query( $sql ) ) {
			throw new RuntimeException( 'Cannot read the rows of the table ' . $table . ': ' . $wpdb->dbh->error );
		}

		$result = $wpdb->dbh->use_result();

		if ( false === $result ) {
			throw new RuntimeException( 'Cannot read the rows of the table ' . $table . ': ' . $wpdb->dbh->error );
		}

		while ( $row = $result->fetch_row() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the idiom of reading a result row by row.
			$rows[] = $row;

			foreach ( $row as $cell ) {
				$size += null === $cell ? 1 : strlen( $cell );
			}

			if ( $size >= $this->read_cap ) {
				break;
			}
		}

		$error       = $wpdb->dbh->error;
		$this->ended = count( $rows ) < $limit && $size < $this->read_cap;
		$result->free();

		if ( '' !== $error && ! $this->ended && empty( $rows ) ) {
			throw new RuntimeException( 'Cannot read the rows of the table ' . $table . ': ' . $error );
		}

		if ( '' !== $error && $this->ended ) {
			throw new RuntimeException( 'The rows of the table ' . $table . ' were cut short: ' . $error );
		}

		return array( 'rows' => $rows );
	}

	/**
	 * Checks the rows read by $wpdb->get_results() (a database layer that is not mysqli, whole batch in memory).
	 *
	 * @param array<int,array<int,mixed>>|null $rows  Rows, or null on an error.
	 * @param int                              $limit Rows asked.
	 * @param string                           $table Table name (for the message of an error).
	 * @return array{rows: array<int,array<int,mixed>>}
	 * @throws RuntimeException When the query failed.
	 */
	private function plain_rows( $rows, $limit, $table ) {
		global $wpdb;

		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( 'Cannot read the rows of the table ' . $table . ': ' . $wpdb->last_error );
		}

		$this->ended = count( $rows ) < $limit;

		return array( 'rows' => $rows );
	}

	/**
	 * The values of the primary key columns of a row, as the strings read from the database.
	 *
	 * @param array<string,mixed> $cur Reading state of the table.
	 * @param array<int,mixed>    $row Row (numeric keys, in the order of the columns).
	 * @return array<int,string>
	 */
	private function primary_key_values( array $cur, array $row ) {
		$values = array();

		foreach ( $cur['pk'] as $pk_column ) {
			foreach ( $cur['cols'] as $i => $column ) {
				if ( $column['n'] === $pk_column ) {
					$values[] = (string) $row[ $i ];
				}
			}
		}

		return $values;
	}

	/**
	 * Formats a value for an INSERT: NULL, a bare number, a hexadecimal literal, or a quoted string.
	 *
	 * @param mixed  $value Value read from the database.
	 * @param string $kind  Column kind ("n", "b" or "s").
	 * @return string
	 */
	private function format_value( $value, $kind ) {
		if ( null === $value ) {
			return 'NULL';
		}

		$value = (string) $value;

		if ( 'b' === $kind ) {
			return '' === $value ? "''" : '0x' . $value;
		}

		if ( 'n' === $kind && 1 === preg_match( '/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/', $value ) ) {
			return $value;
		}

		return $this->quote( $value );
	}

	/**
	 * Quotes a string value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function quote( $value ) {
		global $wpdb;

		if ( $this->native_escape && $wpdb->dbh instanceof mysqli ) {
			return "'" . $wpdb->dbh->real_escape_string( $value ) . "'";
		}

		return "'" . strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"'"    => "\\'",
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/**
	 * Quotes a table or column name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function quote_identifier( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}
}
