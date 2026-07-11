<?php
/**
 * GitHub Release theme updater.
 *
 * Copyright (C) 2026 Morton Li.
 *
 * This program is free software: you can redistribute it and/or modify it under
 * the terms of the GNU General Public License as published by the Free Software
 * Foundation, version 3 of the License.
 *
 * @package Origin
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

/**
 * 通过 GitHub Release 为 Origin 提供原生主题更新信息。
 */
final class Origin_GitHub_Theme_Updater {
	/** 主题在 WordPress 中使用的目录标识。 */
	private const THEME_STYLESHEET = 'origin';

	/** style.css 中声明的更新来源。 */
	private const UPDATE_URI = 'https://github.com/Morton-Li/Origin-Theme';

	/** GitHub 最新正式 Release 接口。 */
	private const RELEASE_API_URL = 'https://api.github.com/repos/Morton-Li/Origin-Theme/releases/latest';

	/** GitHub Release 页面及附件允许使用的主机名。 */
	private const RELEASE_HOST = 'github.com';

	/** 成功结果的站点瞬态缓存键。 */
	private const CACHE_KEY = 'origin_github_release';

	/** 正常 Release 信息缓存六小时。 */
	private const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/** 请求失败时缓存十五分钟，避免短时间内重复访问 GitHub。 */
	private const FAILURE_CACHE_TTL = 15 * MINUTE_IN_SECONDS;

	/** 当前版本要求的最低 WordPress 版本。 */
	private const REQUIRES_WORDPRESS = '7.0';

	/** 当前版本完成兼容性验证的 WordPress 版本。 */
	private const TESTED_WORDPRESS = '7.0';

	/** 当前版本要求的最低 PHP 版本。 */
	private const REQUIRES_PHP = '8.5';

	/**
	 * 注册主题更新扩展点。
	 */
	public static function register(): void {
		add_filter('update_themes_github.com', array(self::class, 'filter_update'), 10, 4);
		add_action('upgrader_process_complete', array(self::class, 'clear_release_cache'), 9, 2);
	}

	/**
	 * 将最新 GitHub Release 转换为 WordPress 主题更新响应。
	 *
	 * @param array|false          $update           同一更新主机上已有的更新结果。
	 * @param array<string,string> $theme_data       WordPress 读取到的主题头部信息。
	 * @param string               $theme_stylesheet 主题目录标识。
	 * @param string[]             $locales          站点已安装的语言代码。
	 * @return array<string,string>|false 更新信息；无法提供更新时返回原结果。
	 */
	public static function filter_update(array|false $update, array $theme_data, string $theme_stylesheet, array $locales): array|false {
		unset($locales);

		if (false !== $update || ! self::is_origin_theme($theme_data, $theme_stylesheet)) {
			return $update;
		}

		$current_version = $theme_data['Version'] ?? '';

		if ('' === $current_version) {
			return false;
		}

		$release = self::get_latest_release($current_version);

		if (false === $release) {
			return false;
		}

		return array(
			'theme'        => self::THEME_STYLESHEET,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires'     => self::REQUIRES_WORDPRESS,
			'tested'       => self::TESTED_WORDPRESS,
			'requires_php' => self::REQUIRES_PHP,
		);
	}

	/**
	 * Origin 更新完成后清理 Release 缓存，使下一次检查重新读取 GitHub。
	 *
	 * @param WP_Upgrader         $upgrader   执行本次升级的 WordPress 升级器。
	 * @param array<string,mixed> $hook_extra 本次升级的类型、动作与目标列表。
	 */
	public static function clear_release_cache(WP_Upgrader $upgrader, array $hook_extra): void {
		unset($upgrader);

		if ('theme' !== ($hook_extra['type'] ?? '') || 'update' !== ($hook_extra['action'] ?? '')) {
			return;
		}

		$updated_themes = array();

		if (isset($hook_extra['theme']) && is_string($hook_extra['theme'])) {
			$updated_themes[] = $hook_extra['theme'];
		}

		if (isset($hook_extra['themes']) && is_array($hook_extra['themes'])) {
			$updated_themes = array_merge($updated_themes, $hook_extra['themes']);
		}

		if (in_array(self::THEME_STYLESHEET, $updated_themes, true)) {
			delete_site_transient(self::CACHE_KEY);
		}
	}

	/**
	 * 判断动态更新过滤器当前处理的是否为 Origin。
	 *
	 * @param array<string,string> $theme_data       主题头部信息。
	 * @param string               $theme_stylesheet 主题目录标识。
	 */
	private static function is_origin_theme(array $theme_data, string $theme_stylesheet): bool {
		$update_uri = untrailingslashit($theme_data['UpdateURI'] ?? '');

		return self::THEME_STYLESHEET === $theme_stylesheet && self::UPDATE_URI === $update_uri;
	}

	/**
	 * 获取缓存或远端的最新正式 Release。
	 *
	 * @param string $current_version 当前安装的主题版本，用于构造 GitHub User-Agent。
	 * @return array{version:string,url:string,package:string}|false Release 信息；不可用时返回 false。
	 */
	private static function get_latest_release(string $current_version): array|false {
		$cached = get_site_transient(self::CACHE_KEY);

		if (is_array($cached) && 'unavailable' === ($cached['status'] ?? '')) {
			return false;
		}

		if (
			is_array($cached)
			&& 'available' === ($cached['status'] ?? '')
			&& isset($cached['release'])
			&& is_array($cached['release'])
			&& self::is_valid_release_data($cached['release'])
		) {
			return $cached['release'];
		}

		$release = self::request_latest_release($current_version);

		if (false === $release) {
			set_site_transient(
				self::CACHE_KEY,
				array('status' => 'unavailable'),
				self::FAILURE_CACHE_TTL
			);

			return false;
		}

		set_site_transient(
			self::CACHE_KEY,
			array(
				'status'  => 'available',
				'release' => $release,
			),
			self::CACHE_TTL
		);

		return $release;
	}

	/**
	 * 请求并校验 GitHub 最新正式 Release。
	 *
	 * @param string $current_version 当前安装的主题版本。
	 * @return array{version:string,url:string,package:string}|false Release 信息；请求或校验失败时返回 false。
	 */
	private static function request_latest_release(string $current_version): array|false {
		$response = wp_remote_get(
			self::RELEASE_API_URL,
			array(
				'headers' => array(
					'Accept'               => 'application/vnd.github+json',
					'User-Agent'           => 'Origin-Theme/' . self::sanitize_version_for_user_agent($current_version),
					'X-GitHub-Api-Version' => '2022-11-28',
				),
				'timeout' => 10,
			)
		);

		if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
			return false;
		}

		$release = json_decode(wp_remote_retrieve_body($response), true);

		if (! is_array($release) || ! empty($release['draft']) || ! empty($release['prerelease'])) {
			return false;
		}

		$version = self::extract_version($release['tag_name'] ?? '');
		$url     = is_string($release['html_url'] ?? null) ? $release['html_url'] : '';
		$assets  = is_array($release['assets'] ?? null) ? $release['assets'] : array();

		if (false === $version || ! self::is_trusted_release_url($url)) {
			return false;
		}

		$package = self::find_release_package($assets, $version);

		if (false === $package) {
			return false;
		}

		return array(
			'version' => $version,
			'url'     => $url,
			'package' => $package,
		);
	}

	/**
	 * 从标准 Release 标签中提取主题版本号。
	 *
	 * @param mixed $tag_name GitHub 返回的标签名称。
	 * @return string|false 不带 v 前缀的版本号；格式不合法时返回 false。
	 */
	private static function extract_version(mixed $tag_name): string|false {
		if (! is_string($tag_name) || 1 !== preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+)$/D', $tag_name, $matches)) {
			return false;
		}

		return $matches[1];
	}

	/**
	 * 在 Release 附件中查找由打包工作流生成的精确 ZIP 文件。
	 *
	 * @param array<int,mixed> $assets  GitHub Release 附件列表。
	 * @param string           $version 不带 v 前缀的版本号。
	 * @return string|false 可信下载地址；没有匹配附件时返回 false。
	 */
	private static function find_release_package(array $assets, string $version): string|false {
		$expected_name = self::THEME_STYLESHEET . '-' . $version . '.zip';

		foreach ($assets as $asset) {
			if (! is_array($asset) || $expected_name !== ($asset['name'] ?? '') || 'uploaded' !== ($asset['state'] ?? '')) {
				continue;
			}

			$package = is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';

			if (self::is_trusted_release_url($package)) {
				return $package;
			}
		}

		return false;
	}

	/**
	 * 校验缓存中的标准化 Release 数据。
	 *
	 * @param array<string,mixed> $release Release 数据。
	 */
	private static function is_valid_release_data(array $release): bool {
		return isset($release['version'], $release['url'], $release['package'])
			&& is_string($release['version'])
			&& false !== self::extract_version('v' . $release['version'])
			&& is_string($release['url'])
			&& self::is_trusted_release_url($release['url'])
			&& is_string($release['package'])
			&& self::is_trusted_release_url($release['package']);
	}

	/**
	 * 限定更新页面和安装包必须来自 GitHub HTTPS 地址。
	 *
	 * @param string $url 待校验地址。
	 */
	private static function is_trusted_release_url(string $url): bool {
		$scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
		$host   = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

		return 'https' === $scheme && self::RELEASE_HOST === $host;
	}

	/**
	 * 清理 User-Agent 中不应出现的版本字符。
	 *
	 * @param string $version 当前主题版本。
	 */
	private static function sanitize_version_for_user_agent(string $version): string {
		$sanitized = preg_replace('/[^0-9A-Za-z._-]/', '', $version);

		return is_string($sanitized) && '' !== $sanitized ? $sanitized : 'unknown';
	}
}
