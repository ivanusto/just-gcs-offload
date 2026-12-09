<?php
/**
 * Just GCS Offload Media Handler
 * Hooks into WordPress media upload, URL rewrite, and deletion processes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class Just_WP_GCS_Media_Handler {

	/**
	 * Upper bound on attachments queued before the queue is flushed early.
	 *
	 * A single request can touch a very large number of attachments - a WP-CLI
	 * import loop, for instance - and deferring all of them to the very end of
	 * the run would be neither memory-friendly nor crash-safe.
	 */
	const QUEUE_FLUSH_THRESHOLD = 100;

	/**
	 * @var Just_WP_GCS_Client
	 */
	private $client;

	/**
	 * Attachment IDs queued for offload, keyed by ID.
	 *
	 * @var array<int,bool>
	 */
	private $queued = array();

	/**
	 * Offloaded URLs resolved for uploads-relative paths found in content.
	 *
	 * An empty string marks a path that stays local.
	 *
	 * @var array<string,string>
	 */
	private $content_urls = array();

	/**
	 * Constructor
	 */
	public function __construct( $client ) {
		$this->client = $client;

		/*
		 * Queue offloads rather than running them inline. WordPress saves the
		 * attachment metadata once per generated sub-size (see
		 * _wp_make_subsizes()), so uploading on every call re-uploads every file
		 * already on disk and makes the number of GCS requests grow with the
		 * square of the sub-size count. Running once at the end of the request
		 * also means "delete local files" happens after sub-size generation has
		 * finished, instead of removing the source image it still needs.
		 */
		add_filter( 'wp_update_attachment_metadata', array( $this, 'queue_attachment_offload' ), 10, 2 );
		add_action( 'shutdown', array( $this, 'process_queued_offloads' ), 20 );

		// The block editor stores the URL from the upload response in the post
		// content, so that response must not be built before the offload.
		add_filter( 'rest_request_after_callbacks', array( $this, 'offload_before_rest_response' ), 10, 3 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'offload_before_js_response' ), 10, 2 );

		// Hook into URL retrieval filters to rewrite local URLs to GCS URLs
		add_filter( 'wp_get_attachment_url', array( $this, 'gcs_get_attachment_url' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'gcs_image_downsize' ), 10, 3 );
		add_filter( 'wp_calculate_image_srcset_sources', array( $this, 'gcs_image_srcset_sources' ), 10, 5 );

		// Rewrite local URLs already stored in post content. Runs after
		// wp_filter_content_tags() (priority 12) has added srcset attributes.
		add_filter( 'the_content', array( $this, 'rewrite_content_urls' ), 20 );

		// Hook into attachment deletion to clean up GCS files
		add_action( 'delete_attachment', array( $this, 'delete_attachment_files' ) );

		// Fetch offloaded files back from GCS on demand when a local copy is needed
		// (e.g. the built-in image editor) but was deleted after offload
		add_filter( 'get_attached_file', array( $this, 'maybe_rehydrate_local_file' ), 10, 2 );
	}

	/**
	 * Queue an attachment to be offloaded at the end of the request.
	 *
	 * @since 1.5.0
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment post ID.
	 * @return array The metadata, unchanged.
	 */
	public function queue_attachment_offload( $metadata, $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( $attachment_id > 0 ) {
			$this->queued[ $attachment_id ] = true;

			if ( count( $this->queued ) > self::QUEUE_FLUSH_THRESHOLD ) {
				// Hold back the attachment currently being written: more of its
				// sub-sizes are probably still to come, and offloading it now
				// would upload a partial set.
				unset( $this->queued[ $attachment_id ] );
				$this->process_queued_offloads();
				$this->queued[ $attachment_id ] = true;
			}
		}

		return $metadata;
	}

	/**
	 * Offload every attachment queued during this request.
	 *
	 * @since 1.5.0
	 */
	public function process_queued_offloads() {
		if ( empty( $this->queued ) ) {
			return;
		}

		$attachment_ids = array_keys( $this->queued );
		$this->queued   = array();

		foreach ( $attachment_ids as $attachment_id ) {
			$this->offload_attachment( $attachment_id );
		}
	}

	/**
	 * Offload one queued attachment now instead of waiting for shutdown.
	 *
	 * @since 1.6.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True when the attachment was queued and has been processed.
	 */
	public function flush_queued_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( ! isset( $this->queued[ $attachment_id ] ) ) {
			return false;
		}

		unset( $this->queued[ $attachment_id ] );
		$this->offload_attachment( $attachment_id );

		return true;
	}

	/**
	 * Offload a freshly uploaded attachment before its REST response is sent.
	 *
	 * WP_REST_Attachments_Controller computes `source_url` and every
	 * `media_details.sizes[*].source_url` in the same request as the upload,
	 * long before the shutdown queue runs. At that point the attachment has no
	 * `_wp_gcs_info` yet, so the URL filters return the local URL, and the block
	 * editor writes that URL into the post content where nothing rewrites it
	 * later. Offloading here, after the controller has saved the final
	 * metadata, and rebuilding the response yields the GCS or CDN URL instead.
	 *
	 * Covers every route of the controller that returns a single attachment:
	 * the upload itself, image edits, post-processing, and the WordPress 7.1
	 * sideload and finalize calls.
	 *
	 * @since 1.6.0
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to the client.
	 * @param array                                            $handler  Route handler used for the request.
	 * @param WP_REST_Request                                  $request  Request used to generate the response.
	 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed The response, rebuilt when an offload ran.
	 */
	public function offload_before_rest_response( $response, $handler, $request ) {
		if ( empty( $this->queued ) || ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		$controller = ( isset( $handler['callback'] ) && is_array( $handler['callback'] ) ) ? reset( $handler['callback'] ) : null;
		if ( ! $controller instanceof WP_REST_Attachments_Controller ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return $response;
		}

		if ( ! $this->flush_queued_attachment( $data['id'] ) ) {
			return $response;
		}

		$post = get_post( (int) $data['id'] );
		if ( ! $post ) {
			return $response;
		}

		// Only the body is replaced: the status, the Location header and the
		// links set by the controller stay as they were.
		$rebuilt = $controller->prepare_item_for_response( $post, $request );
		if ( $rebuilt instanceof WP_REST_Response ) {
			$response->set_data( $rebuilt->get_data() );
		}

		return $response;
	}

	/**
	 * Offload a freshly uploaded attachment before the media modal sees it.
	 *
	 * The media modal uploads through admin-ajax (`upload-attachment`), whose
	 * response comes from wp_prepare_attachment_for_js() in the same request,
	 * before the shutdown queue runs. The modal keeps that response as the
	 * attachment model, so inserting the new file into the block editor would
	 * write its local URL into the post content. The same applies to the
	 * cropped images returned by `crop-image`.
	 *
	 * @since 1.6.0
	 *
	 * @param array   $response   Attachment data for JavaScript.
	 * @param WP_Post $attachment Attachment object.
	 * @return array The data, rebuilt when an offload ran.
	 */
	public function offload_before_js_response( $response, $attachment ) {
		if ( empty( $this->queued ) || ! $attachment instanceof WP_Post ) {
			return $response;
		}

		if ( ! $this->flush_queued_attachment( $attachment->ID ) ) {
			return $response;
		}

		// The attachment has left the queue, so the nested call passes
		// straight through this filter.
		$rebuilt = wp_prepare_attachment_for_js( $attachment );

		return is_array( $rebuilt ) ? $rebuilt : $response;
	}

	/**
	 * Upload an attachment's original, companion and sub-size files to GCS.
	 *
	 * Reads the metadata fresh instead of trusting the array passed to the
	 * metadata filter: by the time this runs the sub-sizes have been generated
	 * and saved, so the stored metadata is the complete picture.
	 *
	 * @since 1.5.0 Replaces upload_attachment_files(), which ran on every
	 *              metadata save.
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	public function offload_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		// The attachment may have been deleted after it was queued.
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}

		$bucket = get_option( 'just_wp_gcs_bucket' );
		if ( empty( $bucket ) ) {
			return;
		}

		// Some attachments, such as the site icon, must remain on local storage.
		if ( $this->should_skip_attachment( $attachment_id ) ) {
			return;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$metadata = is_array( $metadata ) ? $metadata : array();

		$prefix     = get_option( 'just_wp_gcs_prefix', '' );
		$upload_dir = wp_upload_dir();
		$basedir    = $upload_dir['basedir'];

		// Retrieve the main file path
		$main_file = ! empty( $metadata['file'] ) ? $metadata['file'] : get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $main_file ) ) {
			return;
		}

		// Collect the main file, its companion files and every sub-size that is
		// actually present on disk. WordPress 7.1 client-side media processing
		// writes metadata in two requests - the upload and the finalize call -
		// so this runs once per request; files already uploaded and removed
		// locally simply fall out of the list on the second pass.
		$files_to_upload = array();

		foreach ( just_wp_gcs_collect_attachment_files( $metadata, $main_file ) as $relative_path ) {
			$local_path = $basedir . '/' . $relative_path;
			if ( ! file_exists( $local_path ) ) {
				continue;
			}
			$files_to_upload[] = array(
				'local_path' => $local_path,
				'gcs_key'    => $this->build_gcs_key( $prefix, $relative_path ),
			);
		}

		// Perform uploads
		$uploaded_successfully = array();
		$failed_uploads        = array();

		foreach ( $files_to_upload as $file_info ) {
			$upload = $this->client->upload_file( $file_info['local_path'], $file_info['gcs_key'] );
			if ( is_wp_error( $upload ) ) {
				$failed_uploads[] = array(
					'file'  => $file_info['local_path'],
					'error' => $upload->get_error_message()
				);
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf( 'Just GCS Offload: Upload failed for %s. Error: %s', $file_info['local_path'], $upload->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only logs when WP_DEBUG is enabled.
				}
			} else {
				$uploaded_successfully[] = $file_info;
			}
		}

		// Save the offload marker and delete local files if configured and everything succeeded
		if ( count( $uploaded_successfully ) > 0 && count( $failed_uploads ) === 0 ) {
			// Save sync metadata
			$gcs_info = array(
				'bucket' => $bucket,
				'prefix' => $prefix,
				'file'   => $main_file
			);
			update_post_meta( $attachment_id, '_wp_gcs_info', $gcs_info );

			// The object is in the bucket again, so a previously failed
			// rehydration attempt must no longer be suppressed.
			delete_transient( $this->rehydrate_failure_key( $attachment_id ) );

			// Check delete local config
			$delete_local = get_option( 'just_wp_gcs_delete_local', '0' );
			if ( $delete_local === '1' ) {
				foreach ( $uploaded_successfully as $file_info ) {
					wp_delete_file( $file_info['local_path'] );
				}
			}
		}
	}

	/**
	 * Determine whether a missing local file may be fetched back from GCS.
	 *
	 * `get_attached_file` also fires on read-only paths, most importantly
	 * wp_prepare_attachment_for_js(), which core runs once per attachment
	 * whenever the Media Library grid, the block editor media picker, or any
	 * similar browser loads a page of results. Rehydrating there turns a single
	 * screen into dozens of full-size bucket downloads, so the default is to
	 * refuse and allow only the requests that genuinely need bytes on disk.
	 *
	 * @since 1.4.1
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True when rehydration is allowed for the current request.
	 */
	private function should_rehydrate( $attachment_id ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$allow = true;
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads the action name to identify the context; core authorises the request itself.
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			$allow  = in_array( $action, array( 'image-editor', 'imgedit-preview', 'crop-image' ), true );
		}

		/**
		 * Filters whether a missing local file may be downloaded back from GCS.
		 *
		 * Tools that legitimately need the local original, such as thumbnail
		 * regenerators, can opt in through this filter.
		 *
		 * @since 1.4.1
		 *
		 * @param bool $allow         Whether rehydration is allowed.
		 * @param int  $attachment_id Attachment post ID.
		 */
		return (bool) apply_filters( 'just_wp_gcs_rehydrate', $allow, $attachment_id );
	}

	/**
	 * Download the attached file back from GCS when the local copy is missing.
	 *
	 * Runs only in the contexts allowed by should_rehydrate(), so browsing the
	 * Media Library never triggers bucket downloads. Each attachment is
	 * attempted at most once per request, and a failed attempt is remembered for
	 * an hour so a missing object is not re-requested on every page load.
	 *
	 * @param string $file          Local file path.
	 * @param int    $attachment_id Attachment post ID.
	 * @return string The local file path (unchanged).
	 */
	public function maybe_rehydrate_local_file( $file, $attachment_id ) {
		static $attempted = array();

		if ( empty( $file ) || isset( $attempted[ $attachment_id ] ) || file_exists( $file ) ) {
			return $file;
		}

		if ( ! $this->should_rehydrate( $attachment_id ) ) {
			return $file;
		}

		$failure_key = $this->rehydrate_failure_key( $attachment_id );
		if ( get_transient( $failure_key ) ) {
			return $file;
		}

		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) ) {
			return $file;
		}

		$attempted[ $attachment_id ] = true;

		$relative_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $relative_path ) ) {
			return $file;
		}

		$prefix = isset( $gcs_info['prefix'] ) ? $gcs_info['prefix'] : '';
		$result = $this->client->download_file( $this->build_gcs_key( $prefix, $relative_path ), $file );

		if ( is_wp_error( $result ) ) {
			// Remember the failure so an object that is missing from the bucket
			// is not requested again on every subsequent request.
			set_transient( $failure_key, 1, HOUR_IN_SECONDS );

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( sprintf( 'Just GCS Offload: Rehydrate failed for attachment %d: %s', $attachment_id, $result->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only logs when WP_DEBUG is enabled.
			}
		}

		return $file;
	}

	/**
	 * Transient key holding the last failed rehydration attempt.
	 *
	 * @since 1.4.1
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string Transient key.
	 */
	private function rehydrate_failure_key( $attachment_id ) {
		return 'just_wp_gcs_nodl_' . (int) $attachment_id;
	}

	/**
	 * Rewrite attachment URL to GCS URL.
	 */
	public function gcs_get_attachment_url( $url, $attachment_id ) {
		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) ) {
			return $url;
		}

		$upload_dir = wp_upload_dir();
		$baseurl    = isset( $upload_dir['baseurl'] ) ? $upload_dir['baseurl'] : '';
		if ( empty( $baseurl ) || empty( $url ) ) {
			return $url;
		}

		// If URL matches local uploads URL base, rewrite it
		if ( strpos( $url, $baseurl ) === 0 ) {
			$relative_path = substr( $url, strlen( $baseurl ) );
			$relative_path = ltrim( $relative_path, '/' );
			$gcs_url       = $this->get_gcs_url( $gcs_info, $relative_path );
			if ( ! empty( $gcs_url ) ) {
				return $gcs_url;
			}
		}

		return $url;
	}

	/**
	 * Short-circuit image downsizing to return GCS URL and size details.
	 *
	 * @param bool|array   $downsize      Short-circuit value from earlier filters.
	 * @param int          $attachment_id Attachment post ID.
	 * @param string|int[] $size          Registered size name, or array( width, height ).
	 * @return array|false array( url, width, height, is_intermediate ), or false to defer to WordPress.
	 */
	public function gcs_image_downsize( $downsize, $attachment_id, $size ) {
		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) ) {
			return false; // Skip and let WP handle locally
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! $metadata || ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
			return false;
		}

		$relative_dir = dirname( $metadata['file'] );
		if ( $relative_dir === '.' ) {
			$relative_dir = '';
		}

		$width           = 0;
		$height          = 0;
		$is_intermediate = false;
		$file_name       = '';

		if ( $size === 'full' ) {
			$file_name = basename( $metadata['file'] );
			$width     = isset( $metadata['width'] ) ? (int) $metadata['width'] : 0;
			$height    = isset( $metadata['height'] ) ? (int) $metadata['height'] : 0;
		} else {
			/*
			 * Let core resolve the requested size. This covers registered size
			 * names and array( width, height ) requests, for which it picks the
			 * smallest sub-size that is large enough and matches the aspect ratio,
			 * and constrains the reported dimensions to the requested box. It
			 * reads metadata only and never calls image_downsize(), so it cannot
			 * recurse back into this filter.
			 */
			$intermediate = image_get_intermediate_size( $attachment_id, $size );

			if ( ! is_array( $intermediate ) || empty( $intermediate['file'] ) ) {
				/*
				 * No sub-size matched, e.g. sub-sizes were never generated.
				 * Returning false hands control back to image_downsize(), which
				 * falls back to the original via wp_get_attachment_url() - already
				 * rewritten to GCS by gcs_get_attachment_url() - and applies
				 * image_constrain_size_for_editor() to the reported dimensions.
				 */
				return false;
			}

			/*
			 * 'file' is a bare basename sitting next to $metadata['file'], the same
			 * relationship image_downsize() assumes when it swaps the basename of
			 * the full-size URL. $intermediate['path'] is deliberately not used: it
			 * is uploads-relative rather than absolute, is missing when
			 * $metadata['file'] is empty, and gains a './' prefix on flat upload
			 * structures.
			 */
			$file_name       = $intermediate['file'];
			$width           = isset( $intermediate['width'] ) ? (int) $intermediate['width'] : 0;
			$height          = isset( $intermediate['height'] ) ? (int) $intermediate['height'] : 0;
			$is_intermediate = true;
		}

		if ( empty( $file_name ) ) {
			return false;
		}

		$relative_path = $relative_dir ? $relative_dir . '/' . $file_name : $file_name;
		$url           = $this->get_gcs_url( $gcs_info, $relative_path );

		if ( empty( $url ) ) {
			return false;
		}

		return array( $url, $width, $height, $is_intermediate );
	}

	/**
	 * Rewrite URLs inside the image srcset attribute.
	 */
	public function gcs_image_srcset_sources( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) || ! is_array( $sources ) ) {
			return $sources;
		}

		$upload_dir = wp_upload_dir();
		$baseurl    = isset( $upload_dir['baseurl'] ) ? $upload_dir['baseurl'] : '';
		if ( empty( $baseurl ) ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( ! is_array( $source ) || empty( $source['url'] ) ) {
				continue;
			}
			$source_url = $source['url'];
			if ( strpos( $source_url, $baseurl ) === 0 ) {
				$relative_path = substr( $source_url, strlen( $baseurl ) );
				$relative_path = ltrim( $relative_path, '/' );
				$gcs_url       = $this->get_gcs_url( $gcs_info, $relative_path );
				if ( ! empty( $gcs_url ) ) {
					$sources[ $width ]['url'] = $gcs_url;
				}
			}
		}

		return $sources;
	}

	/**
	 * Rewrite local uploads URLs in post content to their GCS or CDN URLs.
	 *
	 * Post content stores URLs as text, so the attachment URL filters never see
	 * them. Content written before the attachment was offloaded - by bulk
	 * migration, or by the block editor before 1.6.0 - would otherwise keep
	 * pointing at the local copy, which 404s once "Delete Local Files" has
	 * removed it.
	 *
	 * Only files that belong to an offloaded attachment are rewritten, so a URL
	 * for anything still on local storage is left alone. This catches image
	 * `src` and `srcset`, links to the full-size file, and file, audio and
	 * video blocks alike.
	 *
	 * @since 1.6.0
	 *
	 * @param string $content Post content.
	 * @return string The content with offloaded files pointing at GCS.
	 */
	public function rewrite_content_urls( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		$upload_dir = wp_upload_dir();
		$baseurl    = isset( $upload_dir['baseurl'] ) ? $upload_dir['baseurl'] : '';

		// Match the uploads URL whatever its scheme, so content written before a
		// switch to HTTPS, or with protocol-relative URLs, is handled too.
		$base = preg_replace( '#^https?:#i', '', $baseurl );
		if ( empty( $base ) || 0 !== strpos( $base, '//' ) || false === stripos( $content, $base ) ) {
			return $content;
		}

		// File names never contain these characters: sanitize_file_name()
		// strips them. Stopping at ',' and whitespace splits srcset entries.
		$pattern = '#(?:https?:)?' . preg_quote( $base, '#' ) . '/([^\s"\'<>()\[\]{},?\#]+)#i';

		if ( ! preg_match_all( $pattern, $content, $matches ) ) {
			return $content;
		}

		$this->resolve_content_urls( array_unique( array_map( 'rawurldecode', $matches[1] ) ) );

		return preg_replace_callback(
			$pattern,
			function ( $match ) {
				$path = rawurldecode( $match[1] );
				return empty( $this->content_urls[ $path ] ) ? $match[0] : $this->content_urls[ $path ];
			},
			$content
		);
	}

	/**
	 * Resolve uploads-relative paths to offloaded URLs, in one query.
	 *
	 * Fills $this->content_urls for every path not resolved earlier in the
	 * request.
	 *
	 * @since 1.6.0
	 *
	 * @param string[] $paths Uploads-relative paths.
	 */
	private function resolve_content_urls( $paths ) {
		global $wpdb;

		$candidates = array();
		foreach ( $paths as $path ) {
			if ( ! isset( $this->content_urls[ $path ] ) ) {
				$candidates[ $path ] = $this->attached_file_candidates( $path );
			}
		}

		if ( empty( $candidates ) ) {
			return;
		}

		$attached_files = array_values( array_unique( array_merge( ...array_values( $candidates ) ) ) );
		$placeholders   = implode( ', ', array_fill( 0, count( $attached_files ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One lookup for every file in the content; core has no API to look up several `_wp_attached_file` values. The placeholder list is built from a count.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ( {$placeholders} )", $attached_files ) );

		$owners = array();
		foreach ( (array) $rows as $row ) {
			$owners[ $row->meta_value ] = (int) $row->post_id;
		}

		if ( $owners ) {
			update_postmeta_cache( array_values( $owners ) );
		}

		foreach ( $candidates as $path => $attached_files_for_path ) {
			$this->content_urls[ $path ] = '';

			foreach ( $attached_files_for_path as $attached_file ) {
				if ( empty( $owners[ $attached_file ] ) ) {
					continue;
				}

				$url = $this->get_offloaded_file_url( $owners[ $attached_file ], $path );
				if ( '' !== $url ) {
					$this->content_urls[ $path ] = $url;
					break;
				}
			}
		}
	}

	/**
	 * GCS or CDN URL of one file of an attachment, if that file was offloaded.
	 *
	 * The candidate lookup in attached_file_candidates() is a guess; this is
	 * where it is confirmed against the files the attachment really owns.
	 *
	 * @since 1.6.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $relative_path Uploads-relative path of the file.
	 * @return string Fully-qualified URL, or an empty string when the file is
	 *                not an offloaded file of this attachment.
	 */
	private function get_offloaded_file_url( $attachment_id, $relative_path ) {
		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) ) {
			return '';
		}

		$metadata  = wp_get_attachment_metadata( $attachment_id );
		$metadata  = is_array( $metadata ) ? $metadata : array();
		$main_file = ! empty( $metadata['file'] ) ? $metadata['file'] : get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( ! in_array( $relative_path, just_wp_gcs_collect_attachment_files( $metadata, $main_file ), true ) ) {
			return '';
		}

		return $this->get_gcs_url( $gcs_info, $relative_path );
	}

	/**
	 * Possible `_wp_attached_file` values of the attachment owning a file.
	 *
	 * Derived from the naming WordPress and Modern Image Formats use for the
	 * files of one attachment:
	 *
	 * - sub-sizes: photo-300x200.jpg
	 * - big image threshold and EXIF rotation: photo-scaled.jpg, photo-rotated.jpg
	 *   as the attached file, with the sub-sizes still named after photo.jpg
	 * - Modern Image Formats: photo-jpg.webp, photo-300x200-jpg.webp
	 *
	 * @since 1.6.0
	 *
	 * @param string $relative_path Uploads-relative path of the file.
	 * @return string[] Candidate attached file paths, most specific first.
	 */
	private function attached_file_candidates( $relative_path ) {
		$dir = dirname( $relative_path );
		$dir = ( '.' === $dir ) ? '' : $dir . '/';

		$name = pathinfo( $relative_path, PATHINFO_FILENAME );
		$ext  = pathinfo( $relative_path, PATHINFO_EXTENSION );

		$candidates = array( $relative_path );

		if ( '' === $name || '' === $ext
			|| ! preg_match( '/^(.+?)(-\d+x\d+)?(?:-(jpe?g|png|gif|webp|avif|heic|heif))?$/i', $name, $parts ) ) {
			return $candidates;
		}

		$base   = $parts[1];
		$format = isset( $parts[3] ) ? $parts[3] : '';

		$stems = array( $base . '.' . $ext );
		if ( '' !== $format ) {
			// The modern-format file is the attached file: photo-jpg.webp.
			$stems[] = $base . '-' . $format . '.' . $ext;
			// The original format is the attached file: photo.jpg.
			$stems[] = $base . '.' . $format;
		}

		foreach ( $stems as $stem ) {
			$stem_name = pathinfo( $stem, PATHINFO_FILENAME );
			$stem_ext  = pathinfo( $stem, PATHINFO_EXTENSION );

			$candidates[] = $dir . $stem;
			$candidates[] = $dir . $stem_name . '-scaled.' . $stem_ext;
			$candidates[] = $dir . $stem_name . '-rotated.' . $stem_ext;
		}

		return array_values( array_unique( $candidates ) );
	}

	/**
	 * Clean up GCS objects when attachment is deleted.
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	public function delete_attachment_files( $attachment_id ) {
		$gcs_info = get_post_meta( $attachment_id, '_wp_gcs_info', true );
		if ( ! $gcs_info || ! is_array( $gcs_info ) || empty( $gcs_info['bucket'] ) ) {
			return;
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$metadata = is_array( $metadata ) ? $metadata : array();

		/*
		 * Resolve the main file the same way the upload side does. Only images
		 * carry a 'file' key in their metadata: wp_read_video_metadata() and
		 * wp_read_audio_metadata() return duration, codec and dimensions but no
		 * path, so a video or audio attachment would otherwise resolve to no
		 * files at all and leave its object behind in the bucket.
		 */
		$main_file = ! empty( $metadata['file'] ) ? $metadata['file'] : get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $main_file ) ) {
			return;
		}

		$prefix = isset( $gcs_info['prefix'] ) ? $gcs_info['prefix'] : '';

		foreach ( just_wp_gcs_collect_attachment_files( $metadata, $main_file ) as $relative_path ) {
			$this->client->delete_file( $this->build_gcs_key( $prefix, $relative_path ) );
		}
	}

	/**
	 * Determine whether an attachment must stay on local storage.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True when the attachment must not be offloaded.
	 */
	public function should_skip_attachment( $attachment_id ) {
		return just_wp_gcs_should_skip_attachment( $attachment_id );
	}

	/**
	 * Build GCS Key combining prefix and relative file path.
	 */
	private function build_gcs_key( $prefix, $relative_path ) {
		$key = $relative_path;
		if ( ! empty( $prefix ) ) {
			$key = $prefix . '/' . $key;
		}
		return ltrim( $key, '/' );
	}

	/**
	 * Generate fully-qualified GCS or CDN URL.
	 *
	 * Returns an empty string when there is no object to point at, so callers
	 * keep the local URL. This matters beyond correctness: a URL of
	 * https://storage.googleapis.com/{bucket}/ addresses the bucket rather than
	 * an object, and GCS accounts for that as a ListObjects request. An
	 * attachment carrying GCS metadata but no file path would otherwise make
	 * every page view issue one.
	 *
	 * @param array  $gcs_info      Stored GCS metadata for the attachment.
	 * @param string $relative_path Uploads-relative path of the file.
	 * @return string Fully-qualified URL, or an empty string when none applies.
	 */
	private function get_gcs_url( $gcs_info, $relative_path ) {
		if ( ! is_array( $gcs_info ) ) {
			return '';
		}

		$relative_path = ltrim( (string) $relative_path, '/' );
		if ( '' === $relative_path ) {
			return '';
		}

		$custom_domain = get_option( 'just_wp_gcs_custom_domain' );
		$prefix        = isset( $gcs_info['prefix'] ) ? $gcs_info['prefix'] : '';
		$bucket        = isset( $gcs_info['bucket'] ) ? $gcs_info['bucket'] : '';

		$gcs_key = $this->build_gcs_key( $prefix, $relative_path );
		if ( '' === $gcs_key ) {
			return '';
		}

		// Encode each segment separately so directory separators survive while
		// characters that would otherwise terminate or reshape the path, such as
		// '#', '?' and '%', are escaped.
		$encoded_key = implode( '/', array_map( 'rawurlencode', explode( '/', $gcs_key ) ) );

		if ( ! empty( $custom_domain ) ) {
			return rtrim( $custom_domain, '/' ) . '/' . $encoded_key;
		}

		if ( empty( $bucket ) ) {
			return '';
		}

		return 'https://storage.googleapis.com/' . $bucket . '/' . $encoded_key;
	}
}
