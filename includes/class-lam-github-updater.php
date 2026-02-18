<?php
/**
 * GitHub Releases ベースの自動アップデーター
 *
 * GitHub の公開リポジトリから最新リリースを取得し，
 * WordPress 標準のプラグイン更新 UI で更新できるようにする．
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LAM_GitHub_Updater {

    /** @var string プラグインメインファイルのフルパス */
    private $plugin_file;

    /** @var string e.g. 'lab-achievements-manager/lab-achievements-manager.php' */
    private $plugin_basename;

    /** @var string e.g. 'lab-achievements-manager' */
    private $plugin_slug;

    /** @var string GitHub オーナー名 */
    private $github_owner;

    /** @var string GitHub リポジトリ名 */
    private $github_repo;

    /** @var string GitHub API エンドポイント */
    private $github_api_url;

    /** @var string Transient キー */
    private $transient_key = 'lam_github_update_cache';

    /** @var int キャッシュ有効期間（秒） */
    private $transient_expiry;

    /**
     * @param string $plugin_file プラグインメインファイルのフルパス
     * @param string $owner       GitHub オーナー名
     * @param string $repo        GitHub リポジトリ名
     * @param string $slug        プラグインディレクトリ名
     */
    public function __construct( $plugin_file, $owner, $repo, $slug ) {
        $this->plugin_file     = $plugin_file;
        $this->plugin_basename = plugin_basename( $plugin_file );
        $this->plugin_slug     = $slug;
        $this->github_owner    = $owner;
        $this->github_repo     = $repo;
        $this->github_api_url  = "https://api.github.com/repos/{$owner}/{$repo}/releases/latest";
        $this->transient_expiry = 12 * HOUR_IN_SECONDS;

        add_filter( 'site_transient_update_plugins', array( $this, 'check_for_update' ) );
        add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
        add_filter( 'upgrader_post_install', array( $this, 'after_install' ), 10, 3 );
        add_action( 'delete_site_transient_update_plugins', array( $this, 'clear_cache' ) );
    }

    /**
     * WordPress の更新チェックに GitHub リリース情報を注入する
     */
    public function check_for_update( $transient ) {
        if ( empty( $transient->checked ) ) {
            return $transient;
        }

        $remote = $this->get_remote_release();
        if ( ! $remote ) {
            return $transient;
        }

        $installed_version = isset( $transient->checked[ $this->plugin_basename ] )
            ? $transient->checked[ $this->plugin_basename ]
            : LAM_VERSION;
        $remote_version = ltrim( $remote['tag_name'], 'vV' );

        if ( version_compare( $remote_version, $installed_version, '>' ) ) {
            $obj              = new stdClass();
            $obj->slug        = $this->plugin_slug;
            $obj->plugin      = $this->plugin_basename;
            $obj->new_version = $remote_version;
            $obj->url         = $remote['html_url'];
            $obj->package     = $this->get_download_url( $remote );
            $obj->tested      = '';
            $obj->icons       = array();

            $transient->response[ $this->plugin_basename ] = $obj;
        } else {
            $obj              = new stdClass();
            $obj->slug        = $this->plugin_slug;
            $obj->plugin      = $this->plugin_basename;
            $obj->new_version = $installed_version;
            $obj->url         = '';
            $obj->package     = '';

            $transient->no_update[ $this->plugin_basename ] = $obj;
        }

        return $transient;
    }

    /**
     * 「詳細を表示」リンク押下時のプラグイン情報を返す
     */
    public function plugin_info( $result, $action, $args ) {
        if ( $action !== 'plugin_information' ) {
            return $result;
        }
        if ( ! isset( $args->slug ) || $args->slug !== $this->plugin_slug ) {
            return $result;
        }

        $remote = $this->get_remote_release();
        if ( ! $remote ) {
            return $result;
        }

        $remote_version = ltrim( $remote['tag_name'], 'vV' );

        $info                = new stdClass();
        $info->name          = 'Lab Achievements Manager';
        $info->slug          = $this->plugin_slug;
        $info->version       = $remote_version;
        $info->author        = '<a href="https://kshci-lab.net/">KSHCI Lab</a>';
        $info->homepage      = 'https://kshci-lab.net/';
        $info->requires      = '5.0';
        $info->requires_php  = '7.0';
        $info->download_link = $this->get_download_url( $remote );
        $info->trunk         = $this->get_download_url( $remote );
        $info->last_updated  = isset( $remote['published_at'] ) ? $remote['published_at'] : '';

        $info->sections = array(
            'description' => '研究室の業績（論文・発表）をカスタムDBテーブルで管理し，年度・種別フィルタ付きで表示するプラグイン',
        );

        if ( ! empty( $remote['body'] ) ) {
            $info->sections['changelog'] = nl2br( esc_html( $remote['body'] ) );
        }

        return $info;
    }

    /**
     * ZIP 展開後にディレクトリ名を正しいプラグインスラッグにリネームする
     *
     * GitHub の自動生成 ZIP は "リポジトリ名-タグ名/" に展開されるため，
     * WordPress が期待する "lab-achievements-manager/" にリネームが必要．
     */
    public function after_install( $response, $hook_extra, $result ) {
        if ( ! isset( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->plugin_basename ) {
            return $result;
        }

        global $wp_filesystem;

        $proper_destination = WP_PLUGIN_DIR . '/' . $this->plugin_slug;
        $source             = isset( $result['destination'] ) ? $result['destination'] : '';

        if ( ! $source || trailingslashit( $source ) === trailingslashit( $proper_destination ) ) {
            return $result;
        }

        $wp_filesystem->move( $source, $proper_destination );

        $result['destination']        = $proper_destination;
        $result['destination_name']   = $this->plugin_slug;
        $result['remote_destination'] = $proper_destination;

        activate_plugin( $this->plugin_basename );

        return $result;
    }

    /**
     * キャッシュクリア
     */
    public function clear_cache() {
        delete_transient( $this->transient_key );
    }

    /**
     * GitHub API から最新リリース情報を取得（キャッシュ付き）
     *
     * @return array|false リリースデータ，または失敗時 false
     */
    private function get_remote_release() {
        $cached = get_transient( $this->transient_key );
        if ( false !== $cached ) {
            return $cached ?: false;
        }

        $response = wp_remote_get( $this->github_api_url, array(
            'timeout' => 10,
            'headers' => array(
                'Accept' => 'application/vnd.github.v3+json',
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            return false;
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            set_transient( $this->transient_key, 0, HOUR_IN_SECONDS );
            return false;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body ) || ! isset( $body['tag_name'] ) ) {
            return false;
        }

        $data = array(
            'tag_name'     => $body['tag_name'],
            'html_url'     => $body['html_url'],
            'published_at' => isset( $body['published_at'] ) ? $body['published_at'] : '',
            'body'         => isset( $body['body'] ) ? $body['body'] : '',
            'assets'       => array(),
        );

        if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
            foreach ( $body['assets'] as $asset ) {
                $data['assets'][] = array(
                    'name'                 => $asset['name'],
                    'browser_download_url' => $asset['browser_download_url'],
                );
            }
        }

        set_transient( $this->transient_key, $data, $this->transient_expiry );

        return $data;
    }

    /**
     * リリースからダウンロード URL を決定する
     *
     * アップロードされた ZIP アセットがあればそちらを優先し，
     * なければ GitHub 自動生成のソース ZIP を使用する．
     *
     * @param array $release リリースデータ
     * @return string ダウンロード URL
     */
    private function get_download_url( $release ) {
        if ( ! empty( $release['assets'] ) ) {
            foreach ( $release['assets'] as $asset ) {
                if ( '.zip' === substr( $asset['name'], -4 ) ) {
                    return $asset['browser_download_url'];
                }
            }
        }

        return "https://github.com/{$this->github_owner}/{$this->github_repo}/archive/refs/tags/{$release['tag_name']}.zip";
    }
}
