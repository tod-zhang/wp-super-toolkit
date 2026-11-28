<?php
/**
 * Built-in default snippets seeded into the snippets table on install/upgrade.
 *
 * Each entry has a stable `key` used to remember that it was seeded, so a snippet
 * the site owner deletes is never re-created. Code is stored without the opening
 * `<?php` tag, the same way Code Snippets stores it.
 *
 * @package WP_Super_Toolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	array(
		'key'         => 'rank_math_sitemap_no_cache',
		'name'        => 'Disable Rank Math sitemap cache',
		'description' => "Rank Math's file cache is not invalidated when posts are published through the REST API, so new posts stayed out of the sitemap.",
		'scope'       => 'global',
		'priority'    => 10,
		'active'      => 1,
		'code'        => <<<'PHP'
// Rank Math 的站点地图文件缓存在通过 REST API 发布文章时不会失效，导致新文章不出现在 sitemap 中。
// 关闭缓存后 sitemap 每次实时生成。未安装 Rank Math 时该过滤器不会被调用，等同于无操作。
add_filter( 'rank_math/sitemap/enable_caching', '__return_false' );
PHP
		,
	),
	array(
		'key'         => 'scheduled_post_modified_equals_date',
		'name'        => 'Scheduled posts: modified date = publish date',
		'description' => "Keeps a scheduled post's modified date equal to its publish date after any edit.",
		'scope'       => 'global',
		'priority'    => 10,
		'active'      => 1,
		'code'        => <<<'PHP'
// 定时发布（future）的文章在任何编辑后，都让"修改时间"保持等于"发布时间"，
// 避免文章上线时就显示一个比发布时间更早或更晚的更新时间。
add_filter(
	'wp_insert_post_data',
	static function ( $data ) {
		if ( empty( $data['post_status'] ) || 'future' !== $data['post_status'] || empty( $data['post_date'] ) ) {
			return $data;
		}

		$data['post_modified'] = $data['post_date'];

		$gmt = isset( $data['post_date_gmt'] ) ? (string) $data['post_date_gmt'] : '';
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
			$gmt = get_gmt_from_date( $data['post_date'] );
		}
		$data['post_modified_gmt'] = $gmt;

		return $data;
	},
	99
);
PHP
		,
	),
);
