<?php
/**
 * Plugin Name: Lab Achievements Manager
 * Plugin URI:  https://kshci-lab.net/
 * Description: 研究室の業績（論文・発表）をカスタムDBテーブルで管理し，年度・種別フィルタ付きで表示するプラグイン
 * Version:     1.2.4
 * Author:      KSHCI Lab
 * Author URI:  https://kshci-lab.net/
 * License:     GPL-2.0+
 * Text Domain: lab-achievements-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ============================================================
 * 定数
 * ============================================================ */
define( 'LAM_VERSION',      '1.2.4' );
define( 'LAM_TABLE',        'lab_achievements' );
define( 'LAM_GITHUB_OWNER', 'kshci-lab' );
define( 'LAM_GITHUB_REPO',  'wp_lab_achievement' );
define( 'LAM_PLUGIN_SLUG',  'lab-achievements-manager' );
define( 'LAM_PLUGIN_FILE',  __FILE__ );

/**
 * 業績種別ラベル
 */
function lam_achievement_types() {
    return array(
        'journal'       => '学術論文',
        'letter'        => 'レター論文',
        'review'        => '解説論文',
        'book'          => '書籍',
        'international' => '国際会議',
        'sig'           => '研究会',
        'others'        => '全国大会・その他',
        'misc'          => '寄稿',
    );
}

/**
 * インポート用: 日本語ラベル → achievement_type キー変換マップ
 */
function lam_type_label_to_key() {
    $map = array();
    foreach ( lam_achievement_types() as $key => $label ) {
        $map[ $label ] = $key;
    }
    return $map;
}

/**
 * ショートコードの separate_letter 属性を解釈する．
 * 既定（空・false）はレター論文を学術論文に含めて表示する．
 */
function lam_merge_letter( $separate_letter ) {
    return ! in_array( strtolower( trim( (string) $separate_letter ) ), array( 'true', '1', 'yes' ), true );
}

/**
 * 表示上の種別キー（データの achievement_type は変えない）
 */
function lam_display_type( $type, $merge_letter ) {
    return ( $merge_letter && 'letter' === $type ) ? 'journal' : $type;
}

/**
 * type 属性の WHERE 句を組み立てる．
 * レターを含める表示で type="journal" のときはレター論文も対象にする．
 */
function lam_type_where( $type, $merge_letter, &$where, &$vals ) {
    $type = sanitize_text_field( $type );
    if ( '' === $type ) {
        return;
    }
    if ( $merge_letter && 'journal' === $type ) {
        $where[] = "achievement_type IN ('journal','letter')";
        return;
    }
    $where[] = 'achievement_type = %s';
    $vals[]  = $type;
}

/**
 * 並び順の種別部分（レターを含める表示ではレターを学術論文と同じ順位にする）
 */
function lam_type_order_sql( $merge_letter ) {
    $col = $merge_letter ? "IF(achievement_type='letter','journal',achievement_type)" : 'achievement_type';
    return "FIELD({$col},'journal','letter','review','book','international','sig','others','misc')";
}

/* ============================================================
 * テーブル作成（activation hook）
 * ============================================================ */
function lam_activate() {
    global $wpdb;
    $table   = $wpdb->prefix . LAM_TABLE;
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        achievement_type varchar(50) NOT NULL DEFAULT 'domestic_national',
        authors text NOT NULL,
        title text NOT NULL,
        venue text DEFAULT NULL,
        journal_name varchar(500) DEFAULT NULL,
        volume varchar(50) DEFAULT NULL,
        number varchar(50) DEFAULT NULL,
        pages varchar(50) DEFAULT NULL,
        pub_year smallint(4) unsigned DEFAULT NULL,
        pub_month tinyint(2) unsigned DEFAULT NULL,
        fiscal_year smallint(4) unsigned NOT NULL,
        is_awarded tinyint(1) NOT NULL DEFAULT 0,
        award_name varchar(500) DEFAULT NULL,
        awardee varchar(500) DEFAULT NULL,
        doi varchar(255) DEFAULT NULL,
        url varchar(500) DEFAULT NULL,
        notes text DEFAULT NULL,
        sort_order int(11) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY idx_achievement_type (achievement_type),
        KEY idx_fiscal_year (fiscal_year),
        KEY idx_sort_order (sort_order)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    update_option( 'lam_db_version', LAM_VERSION );
}
register_activation_hook( __FILE__, 'lam_activate' );

/* ============================================================
 * ヘルパー関数
 * ============================================================ */

/**
 * 年度を自動計算（4月始まり）
 */
function lam_calc_fiscal_year( $year, $month ) {
    if ( ! $year ) {
        return 0;
    }
    if ( $month && $month <= 3 ) {
        return (int) $year - 1;
    }
    return (int) $year;
}

/**
 * 書誌情報フォーマット
 */
function lam_format_citation( $item ) {
    $parts = array();

    // 著者: タイトル
    $author_title = '';
    if ( ! empty( $item->authors ) ) {
        $author_title .= esc_html( $item->authors );
    }
    if ( ! empty( $item->title ) ) {
        if ( $author_title ) {
            $author_title .= ': ';
        }
        $author_title .= '&ldquo;' . esc_html( $item->title ) . '&rdquo;';
    }
    if ( $author_title ) {
        $parts[] = $author_title;
    }

    // 誌名・学会名
    if ( ! empty( $item->journal_name ) ) {
        $parts[] = '<em>' . esc_html( $item->journal_name ) . '</em>';
    }

    // 巻・号・ページ
    $vol_parts = array();
    if ( ! empty( $item->volume ) ) {
        $vol_parts[] = 'Vol.&thinsp;' . esc_html( $item->volume );
    }
    if ( ! empty( $item->number ) ) {
        $vol_parts[] = 'No.&thinsp;' . esc_html( $item->number );
    }
    if ( ! empty( $item->pages ) ) {
        $vol_parts[] = 'pp.&thinsp;' . esc_html( $item->pages );
    }
    if ( $vol_parts ) {
        $parts[] = implode( ', ', $vol_parts );
    }

    // 出版年
    if ( ! empty( $item->pub_year ) ) {
        $parts[] = '(' . esc_html( $item->pub_year ) . ')';
    }

    $citation = implode( ', ', $parts ) . '.';

    // DOI
    if ( ! empty( $item->doi ) ) {
        $doi_url   = 'https://doi.org/' . ltrim( $item->doi, 'https://doi.org/' );
        $citation .= ' <a href="' . esc_url( $doi_url ) . '" target="_blank" rel="noopener" class="lab-ach-doi">DOI</a>';
    } elseif ( ! empty( $item->url ) ) {
        $citation .= ' <a href="' . esc_url( $item->url ) . '" target="_blank" rel="noopener" class="lab-ach-link">[Link]</a>';
    }

    // 受賞
    if ( $item->is_awarded && ! empty( $item->award_name ) ) {
        $citation .= ' <span class="lab-ach-award">' . esc_html( $item->award_name ) . '</span>';
    }

    // 備考
    if ( ! empty( $item->notes ) ) {
        $citation .= ' <span class="lab-ach-notes">(' . esc_html( $item->notes ) . ')</span>';
    }

    return $citation;
}

/* ============================================================
 * 管理メニュー
 * ============================================================ */
function lam_admin_menu() {
    add_menu_page(
        '研究業績管理',
        '研究業績',
        'edit_posts',
        'lab-achievements',
        'lam_page_list',
        'dashicons-awards',
        30
    );
    add_submenu_page(
        'lab-achievements',
        '業績一覧',
        '業績一覧',
        'edit_posts',
        'lab-achievements',
        'lam_page_list'
    );
    add_submenu_page(
        'lab-achievements',
        '業績を追加',
        '新規追加',
        'edit_posts',
        'lab-achievements-add',
        'lam_page_edit'
    );
    add_submenu_page(
        'lab-achievements',
        'CSV インポート/エクスポート',
        'インポート/エクスポート',
        'manage_options',
        'lab-achievements-import',
        'lam_page_import_export'
    );
}
add_action( 'admin_menu', 'lam_admin_menu' );

/* ============================================================
 * WP_List_Table サブクラス
 * ============================================================ */
if ( ! class_exists( 'WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Lab_Achievements_List_Table extends WP_List_Table {

    public function __construct() {
        parent::__construct( array(
            'singular' => 'achievement',
            'plural'   => 'achievements',
            'ajax'     => false,
        ) );
    }

    public function get_columns() {
        return array(
            'cb'               => '<input type="checkbox" />',
            'title'            => 'タイトル',
            'authors'          => '著者',
            'achievement_type' => '業績種別',
            'venue_display'    => '発表場所/誌名',
            'pub_date'         => '年月',
            'fiscal_year'      => '年度',
            'is_awarded'       => '受賞',
            'sort_order'       => '表示順',
        );
    }

    protected function get_sortable_columns() {
        return array(
            'title'            => array( 'title', false ),
            'achievement_type' => array( 'achievement_type', false ),
            'pub_date'         => array( 'pub_date', true ),
            'fiscal_year'      => array( 'fiscal_year', true ),
            'sort_order'       => array( 'sort_order', false ),
        );
    }

    protected function get_bulk_actions() {
        return array( 'delete' => '削除' );
    }

    protected function extra_tablenav( $which ) {
        if ( 'top' !== $which ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . LAM_TABLE;

        $sel_year = isset( $_REQUEST['filter_year'] ) ? intval( $_REQUEST['filter_year'] ) : '';
        $sel_type = isset( $_REQUEST['filter_type'] ) ? sanitize_text_field( $_REQUEST['filter_type'] ) : '';

        $years = $wpdb->get_col( "SELECT DISTINCT fiscal_year FROM {$table} ORDER BY fiscal_year DESC" );
        $types = lam_achievement_types();

        echo '<div class="alignleft actions">';

        echo '<select name="filter_year"><option value="">-- 年度 --</option>';
        foreach ( $years as $y ) {
            printf(
                '<option value="%d"%s>%d年度</option>',
                $y,
                selected( $sel_year, $y, false ),
                $y
            );
        }
        echo '</select>';

        echo '<select name="filter_type"><option value="">-- 業績種別 --</option>';
        foreach ( $types as $k => $v ) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr( $k ),
                selected( $sel_type, $k, false ),
                esc_html( $v )
            );
        }
        echo '</select>';

        submit_button( 'フィルタ', '', 'filter_action', false );
        echo '</div>';
    }

    public function prepare_items() {
        global $wpdb;
        $table = $wpdb->prefix . LAM_TABLE;

        $per_page = 30;
        $current  = $this->get_pagenum();

        $where = array( '1=1' );
        $vals  = array();

        if ( ! empty( $_REQUEST['filter_year'] ) ) {
            $where[] = 'fiscal_year = %d';
            $vals[]  = intval( $_REQUEST['filter_year'] );
        }
        if ( ! empty( $_REQUEST['filter_type'] ) ) {
            $where[] = 'achievement_type = %s';
            $vals[]  = sanitize_text_field( $_REQUEST['filter_type'] );
        }
        if ( ! empty( $_REQUEST['s'] ) ) {
            $search  = '%' . $wpdb->esc_like( sanitize_text_field( $_REQUEST['s'] ) ) . '%';
            $where[] = '(title LIKE %s OR authors LIKE %s OR venue LIKE %s OR journal_name LIKE %s)';
            $vals[]  = $search;
            $vals[]  = $search;
            $vals[]  = $search;
            $vals[]  = $search;
        }

        $where_sql = implode( ' AND ', $where );

        // ソート
        // 既定は年度の新しい順，同じ年度の中は年月の新しい順．どの列で並べても，同じ値の中は年月の新しい順にする
        $allowed_order = array( 'title', 'achievement_type', 'pub_date', 'fiscal_year', 'sort_order' );
        $orderby = ( ! empty( $_REQUEST['orderby'] ) && in_array( $_REQUEST['orderby'], $allowed_order, true ) )
            ? $_REQUEST['orderby']
            : 'fiscal_year';
        $order = ( ! empty( $_REQUEST['order'] ) && in_array( strtoupper( $_REQUEST['order'] ), array( 'ASC', 'DESC' ), true ) )
            ? strtoupper( $_REQUEST['order'] )
            : 'DESC';

        $order_sql = ( 'pub_date' === $orderby )
            ? "pub_year {$order}, pub_month {$order}"
            : "{$orderby} {$order}";

        // 件数
        $count_query = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total = $vals
            ? $wpdb->get_var( $wpdb->prepare( $count_query, $vals ) )
            : $wpdb->get_var( $count_query );

        // データ取得
        $offset    = ( $current - 1 ) * $per_page;
        $data_sql  = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$order_sql}, pub_year DESC, pub_month DESC, sort_order DESC, id DESC LIMIT %d OFFSET %d";
        $all_vals  = array_merge( $vals, array( $per_page, $offset ) );
        $this->items = $wpdb->get_results( $wpdb->prepare( $data_sql, $all_vals ) );

        $this->set_pagination_args( array(
            'total_items' => $total,
            'per_page'    => $per_page,
            'total_pages' => ceil( $total / $per_page ),
        ) );

        $this->_column_headers = array(
            $this->get_columns(),
            array(),
            $this->get_sortable_columns(),
        );
    }

    public function column_cb( $item ) {
        return sprintf( '<input type="checkbox" name="achievement_ids[]" value="%d" />', $item->id );
    }

    public function column_title( $item ) {
        $edit_url   = admin_url( 'admin.php?page=lab-achievements-add&id=' . $item->id );
        $delete_url = wp_nonce_url(
            admin_url( 'admin.php?page=lab-achievements&action=delete&id=' . $item->id ),
            'lam_delete_' . $item->id
        );

        $title   = '<strong><a href="' . esc_url( $edit_url ) . '">' . esc_html( mb_strimwidth( $item->title, 0, 80, '...' ) ) . '</a></strong>';
        $actions = array(
            'edit'   => '<a href="' . esc_url( $edit_url ) . '">編集</a>',
            'delete' => '<a href="' . esc_url( $delete_url ) . '" onclick="return confirm(\'本当に削除しますか？\');">削除</a>',
        );
        return $title . $this->row_actions( $actions );
    }

    public function column_default( $item, $col ) {
        switch ( $col ) {
            case 'authors':
                return esc_html( mb_strimwidth( $item->authors, 0, 50, '...' ) );
            case 'achievement_type':
                $types = lam_achievement_types();
                return isset( $types[ $item->achievement_type ] ) ? esc_html( $types[ $item->achievement_type ] ) : esc_html( $item->achievement_type );
            case 'venue_display':
                return esc_html( $item->journal_name ?: $item->venue );
            case 'pub_date':
                if ( empty( $item->pub_year ) ) {
                    return '';
                }
                return esc_html( $item->pub_year . ( ! empty( $item->pub_month ) ? '/' . $item->pub_month : '' ) );
            case 'fiscal_year':
                return esc_html( $item->fiscal_year . '年度' );
            case 'is_awarded':
                return $item->is_awarded ? '<span style="color:#e94560;font-weight:bold;">&#9733;</span>' : '';
            case 'sort_order':
                return esc_html( $item->sort_order );
            default:
                return '';
        }
    }

    public function get_table_classes() {
        return array( 'widefat', 'fixed', 'striped', $this->_args['plural'] );
    }
}

/* ============================================================
 * 管理画面: 一覧ページ
 * ============================================================ */
function lam_page_list() {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;

    // 単体削除処理
    if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete' && isset( $_GET['id'] ) ) {
        $id = intval( $_GET['id'] );
        check_admin_referer( 'lam_delete_' . $id );
        $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
        echo '<div class="notice notice-success"><p>業績を削除しました．</p></div>';
    }

    // 一括削除処理
    if ( isset( $_POST['_wpnonce'] ) && wp_verify_nonce( $_POST['_wpnonce'], 'bulk-achievements' ) ) {
        if ( isset( $_POST['action'] ) && $_POST['action'] === 'delete' && ! empty( $_POST['achievement_ids'] ) ) {
            $ids = array_map( 'intval', $_POST['achievement_ids'] );
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
            echo '<div class="notice notice-success"><p>' . count( $ids ) . '件の業績を削除しました．</p></div>';
        }
    }

    $list_table = new Lab_Achievements_List_Table();
    $list_table->prepare_items();

    echo '<div class="wrap">';
    echo '<h1 class="wp-heading-inline">研究業績一覧</h1>';
    echo '<a href="' . esc_url( admin_url( 'admin.php?page=lab-achievements-add' ) ) . '" class="page-title-action">新規追加</a>';
    echo '<hr class="wp-header-end">';

    echo '<form method="get">';
    echo '<input type="hidden" name="page" value="lab-achievements" />';
    $list_table->search_box( '検索', 'lam-search' );
    echo '</form>';

    echo '<form method="post">';
    // フィルタ用hidden
    if ( ! empty( $_REQUEST['filter_year'] ) ) {
        echo '<input type="hidden" name="filter_year" value="' . intval( $_REQUEST['filter_year'] ) . '" />';
    }
    if ( ! empty( $_REQUEST['filter_type'] ) ) {
        echo '<input type="hidden" name="filter_type" value="' . esc_attr( sanitize_text_field( $_REQUEST['filter_type'] ) ) . '" />';
    }
    $list_table->display();
    echo '</form>';
    echo '</div>';
}

/* ============================================================
 * 管理画面: 追加/編集ページ
 * ============================================================ */
function lam_page_edit() {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;
    $types = lam_achievement_types();

    $id   = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
    $item = null;

    // 保存処理
    if ( isset( $_POST['lam_save_nonce'] ) && wp_verify_nonce( $_POST['lam_save_nonce'], 'lam_save_achievement' ) ) {
        $pub_year  = intval( $_POST['pub_year'] );
        $pub_month = intval( $_POST['pub_month'] );
        $fiscal    = ! empty( $_POST['fiscal_year'] ) ? intval( $_POST['fiscal_year'] ) : lam_calc_fiscal_year( $pub_year, $pub_month );

        // 全角カンマを半角カンマに変換
        $to_half_comma = function( $str ) {
            return str_replace( '，', ',', str_replace( '、', ',', $str ) );
        };

        $data = array(
            'achievement_type' => sanitize_text_field( $_POST['achievement_type'] ),
            'authors'          => $to_half_comma( sanitize_textarea_field( $_POST['authors'] ) ),
            'title'            => $to_half_comma( sanitize_textarea_field( $_POST['title'] ) ),
            'venue'            => $to_half_comma( sanitize_textarea_field( $_POST['venue'] ) ),
            'journal_name'     => $to_half_comma( sanitize_text_field( $_POST['journal_name'] ) ),
            'volume'           => sanitize_text_field( $_POST['volume'] ),
            'number'           => sanitize_text_field( $_POST['number'] ),
            'pages'            => sanitize_text_field( $_POST['pages'] ),
            'pub_year'         => $pub_year ?: null,
            'pub_month'        => $pub_month ?: null,
            'fiscal_year'      => $fiscal,
            'is_awarded'       => isset( $_POST['is_awarded'] ) ? 1 : 0,
            'award_name'       => $to_half_comma( sanitize_text_field( $_POST['award_name'] ) ),
            'awardee'          => $to_half_comma( sanitize_text_field( $_POST['awardee'] ) ),
            'doi'              => sanitize_text_field( $_POST['doi'] ),
            'url'              => esc_url_raw( $_POST['url'] ),
            'notes'            => $to_half_comma( sanitize_textarea_field( $_POST['notes'] ) ),
            'sort_order'       => intval( $_POST['sort_order'] ),
            'updated_at'       => current_time( 'mysql' ),
        );
        $formats = array( '%s','%s','%s','%s','%s','%s','%s','%s','%d','%d','%d','%d','%s','%s','%s','%s','%s','%d','%s' );

        $edit_id = intval( $_POST['achievement_id'] );
        if ( $edit_id ) {
            $wpdb->update( $table, $data, array( 'id' => $edit_id ), $formats, array( '%d' ) );
            $id = $edit_id;
            echo '<div class="notice notice-success"><p>業績を更新しました．</p></div>';
        } else {
            $data['created_at'] = current_time( 'mysql' );
            $formats[]          = '%s';
            $wpdb->insert( $table, $data, $formats );
            $id = $wpdb->insert_id;
            echo '<div class="notice notice-success"><p>業績を追加しました．<a href="' . esc_url( admin_url( 'admin.php?page=lab-achievements' ) ) . '">一覧に戻る</a></p></div>';
        }
    }

    // 編集時はデータ取得
    if ( $id ) {
        $item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
    }

    $v = function( $field ) use ( $item ) {
        return $item ? esc_attr( $item->$field ) : '';
    };

    ?>
    <div class="wrap">
        <h1><?php echo $id ? '業績を編集' : '業績を追加'; ?></h1>
        <form method="post" action="">
            <?php wp_nonce_field( 'lam_save_achievement', 'lam_save_nonce' ); ?>
            <input type="hidden" name="achievement_id" value="<?php echo $id; ?>" />

            <table class="form-table">
                <tr>
                    <th><label for="achievement_type">業績種別 <span class="description">(必須)</span></label></th>
                    <td>
                        <select name="achievement_type" id="achievement_type">
                            <?php foreach ( $types as $k => $label ) : ?>
                                <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $item ? $item->achievement_type : '', $k ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="authors">著者 <span class="description">(必須)</span></label></th>
                    <td><textarea name="authors" id="authors" rows="2" class="large-text"><?php echo $v('authors'); ?></textarea>
                    <p class="description">カンマ区切りで入力（例：山田太郎, 田中花子）</p></td>
                </tr>
                <tr>
                    <th><label for="title">タイトル <span class="description">(必須)</span></label></th>
                    <td><textarea name="title" id="title" rows="2" class="large-text"><?php echo $v('title'); ?></textarea></td>
                </tr>
                <tr>
                    <th><label for="journal_name">誌名もしくは会議名</label></th>
                    <td><input type="text" name="journal_name" id="journal_name" value="<?php echo $v('journal_name'); ?>" class="large-text" /></td>
                </tr>
                <tr>
                    <th><label for="venue">発表場所</label></th>
                    <td><input type="text" name="venue" id="venue" value="<?php echo $v('venue'); ?>" class="large-text" /></td>
                </tr>
                <tr>
                    <th>巻・号・ページ</th>
                    <td>
                        <label>Vol. <input type="text" name="volume" value="<?php echo $v('volume'); ?>" style="width:80px" /></label>
                        <label> No. <input type="text" name="number" value="<?php echo $v('number'); ?>" style="width:80px" /></label>
                        <label> pp. <input type="text" name="pages" value="<?php echo $v('pages'); ?>" style="width:120px" /></label>
                    </td>
                </tr>
                <tr>
                    <th>出版年月</th>
                    <td>
                        <label>年 <input type="number" name="pub_year" value="<?php echo $v('pub_year'); ?>" style="width:100px" min="1900" max="2100" /></label>
                        <label> 月 <input type="number" name="pub_month" value="<?php echo $v('pub_month'); ?>" style="width:70px" min="1" max="12" /></label>
                    </td>
                </tr>
                <tr>
                    <th><label for="fiscal_year">年度</label></th>
                    <td>
                        <input type="number" name="fiscal_year" id="fiscal_year" value="<?php echo $v('fiscal_year'); ?>" style="width:100px" min="1900" max="2100" />
                        <p class="description">出版・口頭発表の実施日が属する年度を入力してください．空欄の場合，出版年月から自動計算されます（4月始まり）</p>
                    </td>
                </tr>
                <tr>
                    <th>受賞</th>
                    <td>
                        <label><input type="checkbox" name="is_awarded" value="1" <?php checked( $item ? $item->is_awarded : 0 ); ?> /> 受賞あり</label>
                        <br />
                        <label>受賞名: <input type="text" name="award_name" value="<?php echo $v('award_name'); ?>" class="regular-text" /></label>
                        <br />
                        <label>受賞者: <input type="text" name="awardee" value="<?php echo $v('awardee'); ?>" class="regular-text" /></label>
                        <p class="description">著者と受賞者が異なる場合に入力してください．空欄の場合は著者が受賞者として表示されます．</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="doi">DOI</label></th>
                    <td><input type="text" name="doi" id="doi" value="<?php echo $v('doi'); ?>" class="large-text" placeholder="10.xxxx/xxxxx" /></td>
                </tr>
                <tr>
                    <th><label for="url">URL</label></th>
                    <td><input type="url" name="url" id="url" value="<?php echo $v('url'); ?>" class="large-text" /></td>
                </tr>
                <tr>
                    <th><label for="notes">備考</label></th>
                    <td><textarea name="notes" id="notes" rows="2" class="large-text"><?php echo $v('notes'); ?></textarea></td>
                </tr>
                <tr>
                    <th><label for="sort_order">表示順</label></th>
                    <td>
                        <input type="number" name="sort_order" id="sort_order" value="<?php echo $item ? esc_attr( $item->sort_order ) : '0'; ?>" style="width:100px" />
                        <p class="description">小さい値ほど上に表示されます</p>
                    </td>
                </tr>
            </table>

            <?php submit_button( $id ? '更新' : '追加' ); ?>
        </form>
    </div>
    <?php
}

/* ============================================================
 * 管理画面: インポート/エクスポート
 * ============================================================ */
function lam_page_import_export() {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;

    // インポート処理
    if ( isset( $_POST['lam_import_nonce'] ) && wp_verify_nonce( $_POST['lam_import_nonce'], 'lam_import_csv' ) ) {
        if ( ! empty( $_FILES['csv_file']['tmp_name'] ) ) {
            $count = lam_import_csv( $_FILES['csv_file']['tmp_name'] );
            if ( is_wp_error( $count ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html( $count->get_error_message() ) . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>' . intval( $count ) . '件の業績をインポートしました．</p></div>';
            }
        } else {
            echo '<div class="notice notice-error"><p>CSVファイルを選択してください．</p></div>';
        }
    }

    ?>
    <div class="wrap">
        <h1>インポート/エクスポート</h1>

        <div class="card" style="max-width:800px;padding:20px;margin-bottom:20px;">
            <h2>CSVエクスポート</h2>
            <p>現在登録されているすべての業績をCSVファイルとしてダウンロードします．</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'lam_export_csv', 'lam_export_nonce' ); ?>
                <input type="hidden" name="action" value="lam_export_csv" />
                <?php submit_button( 'CSVエクスポート', 'primary', 'export', false ); ?>
            </form>
        </div>

        <div class="card" style="max-width:800px;padding:20px;">
            <h2>CSVインポート</h2>
            <p>CSVファイルから業績を一括登録します．1行目はヘッダー行として扱われます．</p>
            <p><strong>CSV列の順序:</strong></p>
            <code>achievement_type, authors, title, venue, journal_name, volume, number, pages, pub_year, pub_month, fiscal_year, is_awarded, award_name, awardee, doi, url, notes, sort_order</code>
            <form method="post" enctype="multipart/form-data" style="margin-top:15px;">
                <?php wp_nonce_field( 'lam_import_csv', 'lam_import_nonce' ); ?>
                <input type="file" name="csv_file" accept=".csv" />
                <?php submit_button( 'インポート', 'primary', 'import', false ); ?>
            </form>
        </div>
    </div>
    <?php
}

/* ============================================================
 * CSVエクスポート
 * ============================================================ */
function lam_handle_export() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( '権限がありません．' );
    }
    check_admin_referer( 'lam_export_csv', 'lam_export_nonce' );

    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;
    $rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY fiscal_year DESC, sort_order ASC", ARRAY_A );

    $filename = 'lab-achievements-' . date( 'Y-m-d' ) . '.csv';

    header( 'Content-Type: text/csv; charset=UTF-8' );
    header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
    header( 'Pragma: no-cache' );
    header( 'Expires: 0' );

    $out = fopen( 'php://output', 'w' );

    // BOM for Excel UTF-8
    fwrite( $out, "\xEF\xBB\xBF" );

    $columns = array(
        'id','achievement_type','authors','title','venue','journal_name',
        'volume','number','pages','pub_year','pub_month','fiscal_year',
        'is_awarded','award_name','awardee','doi','url','notes','sort_order',
    );
    fputcsv( $out, $columns );

    foreach ( $rows as $row ) {
        $line = array();
        foreach ( $columns as $col ) {
            $line[] = isset( $row[ $col ] ) ? $row[ $col ] : '';
        }
        fputcsv( $out, $line );
    }

    fclose( $out );
    exit;
}
add_action( 'admin_post_lam_export_csv', 'lam_handle_export' );

/* ============================================================
 * CSVインポート
 * ============================================================ */
function lam_import_csv( $filepath ) {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;

    $handle = fopen( $filepath, 'r' );
    if ( ! $handle ) {
        return new WP_Error( 'file_error', 'ファイルを開けませんでした．' );
    }

    // BOM除去
    $bom = fread( $handle, 3 );
    if ( $bom !== "\xEF\xBB\xBF" ) {
        rewind( $handle );
    }

    // ヘッダー行
    $header = fgetcsv( $handle );
    if ( ! $header ) {
        fclose( $handle );
        return new WP_Error( 'csv_error', 'CSVヘッダーを読み取れませんでした．' );
    }

    $header = array_map( 'trim', $header );

    $valid_columns = array(
        'achievement_type','authors','title','venue','journal_name',
        'volume','number','pages','pub_year','pub_month','fiscal_year',
        'is_awarded','award_name','awardee','doi','url','notes','sort_order',
    );

    $count = 0;
    $now   = current_time( 'mysql' );

    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        if ( count( $row ) < 3 ) {
            continue;
        }
        $data = array();
        foreach ( $header as $i => $col ) {
            $col = trim( $col );
            // id列は無視
            if ( $col === 'id' || ! in_array( $col, $valid_columns, true ) ) {
                continue;
            }
            $data[ $col ] = isset( $row[ $i ] ) ? $row[ $i ] : '';
        }

        if ( empty( $data['title'] ) || empty( $data['authors'] ) ) {
            continue;
        }

        // 業績種別: 日本語ラベルをキーに変換
        if ( ! empty( $data['achievement_type'] ) ) {
            $label_map = lam_type_label_to_key();
            $type_val  = trim( $data['achievement_type'] );
            if ( isset( $label_map[ $type_val ] ) ) {
                $data['achievement_type'] = $label_map[ $type_val ];
            }
        }

        // 年度自動計算
        if ( empty( $data['fiscal_year'] ) && ! empty( $data['pub_year'] ) ) {
            $data['fiscal_year'] = lam_calc_fiscal_year( $data['pub_year'], $data['pub_month'] ?? 0 );
        }

        $data['created_at'] = $now;
        $data['updated_at'] = $now;

        $wpdb->insert( $table, $data );
        $count++;
    }

    fclose( $handle );
    return $count;
}

/* ============================================================
 * ショートコード: [lab_achievements]
 * ============================================================ */
function lam_shortcode( $atts ) {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;

    $atts = shortcode_atts( array(
        'year'        => '',
        'type'            => '',
        'show_filter'     => 'true',
        'separate_letter' => 'false',
    ), $atts, 'lab_achievements' );

    $merge_letter = lam_merge_letter( $atts['separate_letter'] );

    $where = array( '1=1' );
    $vals  = array();

    if ( $atts['year'] ) {
        $where[] = 'fiscal_year = %d';
        $vals[]  = intval( $atts['year'] );
    }
    lam_type_where( $atts['type'], $merge_letter, $where, $vals );

    $where_sql = implode( ' AND ', $where );
    $sql       = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY fiscal_year DESC, " . lam_type_order_sql( $merge_letter ) . ", pub_year DESC, pub_month DESC, sort_order DESC, id DESC";

    $items = $vals
        ? $wpdb->get_results( $wpdb->prepare( $sql, $vals ) )
        : $wpdb->get_results( $sql );

    if ( ! $items ) {
        return '<p>業績データがありません．</p>';
    }

    // 年度一覧・種別一覧を収集
    $years_avail = array();
    $types_avail = array();
    foreach ( $items as $it ) {
        $years_avail[ $it->fiscal_year ] = true;
        $types_avail[ lam_display_type( $it->achievement_type, $merge_letter ) ] = true;
    }
    krsort( $years_avail );

    $all_types   = lam_achievement_types();
    $type_order  = array_keys( $all_types );

    // 年度→種別→アイテムにグループ化
    $grouped = array();
    foreach ( $items as $it ) {
        $grouped[ $it->fiscal_year ][ lam_display_type( $it->achievement_type, $merge_letter ) ][] = $it;
    }

    ob_start();

    echo '<div class="lab-achievements-container">';

    // フィルタUI
    if ( $atts['show_filter'] === 'true' ) {
        echo '<div class="lab-achievements-filters">';
        echo '<select id="lab-ach-year-filter">';
        echo '<option value="">すべての年度</option>';
        foreach ( array_keys( $years_avail ) as $y ) {
            echo '<option value="' . esc_attr( $y ) . '">' . esc_html( $y ) . '年度</option>';
        }
        echo '</select>';

        echo '<select id="lab-ach-type-filter">';
        echo '<option value="">すべての業績種別</option>';
        foreach ( $all_types as $k => $label ) {
            if ( isset( $types_avail[ $k ] ) ) {
                echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
            }
        }
        echo '</select>';
        echo '<label class="lab-ach-flat-filter"><input type="checkbox" id="lab-ach-flat-filter" checked /> 年度区切りなし</label>';
        echo '<label class="lab-ach-award-filter"><input type="checkbox" id="lab-ach-award-filter" /> 受賞のみ</label>';
        echo '</div>';
    }

    // 年度ページ内リンク
    echo '<div class="lab-achievements-year-nav lam-hidden">';
    foreach ( array_keys( $years_avail ) as $y ) {
        echo '<a href="#lab-ach-year-' . esc_attr( $y ) . '" class="lab-achievements-year-nav-link">' . esc_html( $y ) . '</a>';
    }
    echo '</div>';

    // グループ表示
    foreach ( $grouped as $fy => $by_type ) {
        echo '<div class="lab-achievements-year-group lam-hidden" data-year="' . esc_attr( $fy ) . '">';
        echo '<details class="lab-achievements-year-details" id="lab-ach-year-' . esc_attr( $fy ) . '" open>';
        echo '<summary class="lab-achievements-year-heading">' . esc_html( $fy ) . '年度</summary>';

        foreach ( $type_order as $tk ) {
            if ( ! isset( $by_type[ $tk ] ) ) {
                continue;
            }
            $type_items = $by_type[ $tk ];
            echo '<div class="lab-achievements-type-section" data-type="' . esc_attr( $tk ) . '">';
            echo '<div class="lab-achievements-type-heading">' . esc_html( $all_types[ $tk ] ) . '</div>';
            echo '<ol class="lab-achievements-list">';
            foreach ( $type_items as $it ) {
                $classes = 'lab-achievement-item';
                if ( $it->is_awarded ) {
                    $classes .= ' lab-achievement-awarded';
                }
                echo '<li class="' . esc_attr( $classes ) . '" data-year="' . esc_attr( $it->fiscal_year ) . '" data-type="' . esc_attr( $it->achievement_type ) . '" data-awarded="' . esc_attr( $it->is_awarded ) . '">';
                echo lam_format_citation( $it );
                echo '</li>';
            }
            echo '</ol>';
            echo '</div>';
        }

        echo '</details>';
        echo '</div>';
    }

    // フラット表示（年度区切りなし）：種別のみでグループ化
    $flat_grouped = array();
    foreach ( $items as $it ) {
        $flat_grouped[ lam_display_type( $it->achievement_type, $merge_letter ) ][] = $it;
    }

    echo '<div class="lab-achievements-flat-view">';
    foreach ( $type_order as $tk ) {
        if ( ! isset( $flat_grouped[ $tk ] ) ) {
            continue;
        }
        $flat_items = $flat_grouped[ $tk ];
        echo '<div class="lab-achievements-type-section" data-type="' . esc_attr( $tk ) . '">';
        echo '<div class="lab-achievements-type-heading">' . esc_html( $all_types[ $tk ] ) . '</div>';
        echo '<ol class="lab-achievements-list">';
        foreach ( $flat_items as $it ) {
            $classes = 'lab-achievement-item';
            if ( $it->is_awarded ) {
                $classes .= ' lab-achievement-awarded';
            }
            echo '<li class="' . esc_attr( $classes ) . '" data-year="' . esc_attr( $it->fiscal_year ) . '" data-type="' . esc_attr( $it->achievement_type ) . '" data-awarded="' . esc_attr( $it->is_awarded ) . '">';
            echo lam_format_citation( $it );
            echo '</li>';
        }
        echo '</ol>';
        echo '</div>';
    }
    echo '</div>';

    echo '</div>';

    return ob_get_clean();
}
add_shortcode( 'lab_achievements', 'lam_shortcode' );

/* ============================================================
 * ショートコード [lab_awards]
 * ============================================================ */
function lam_awards_shortcode( $atts ) {
    global $wpdb;
    $table = $wpdb->prefix . LAM_TABLE;

    $atts = shortcode_atts( array(
        'year'            => '',
        'type'            => '',
        'separate_letter' => 'false',
    ), $atts, 'lab_awards' );

    $merge_letter = lam_merge_letter( $atts['separate_letter'] );

    $where = array( 'is_awarded = 1' );
    $vals  = array();

    if ( $atts['year'] ) {
        $where[] = 'fiscal_year = %d';
        $vals[]  = intval( $atts['year'] );
    }
    lam_type_where( $atts['type'], $merge_letter, $where, $vals );

    $where_sql = implode( ' AND ', $where );
    $sql       = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY fiscal_year DESC, " . lam_type_order_sql( $merge_letter ) . ", pub_year DESC, pub_month DESC, sort_order ASC, id DESC";

    $items = $vals
        ? $wpdb->get_results( $wpdb->prepare( $sql, $vals ) )
        : $wpdb->get_results( $sql );

    if ( ! $items ) {
        return '<p>受賞業績はありません．</p>';
    }

    ob_start();
    echo '<ol class="lab-awards-list">';
    foreach ( $items as $it ) {
        echo '<li class="lab-awards-item">';
        echo '<span class="lab-awards-badge-col">';
        if ( ! empty( $it->award_name ) ) {
            echo '<span class="lab-ach-award">' . esc_html( $it->award_name ) . '</span>';
        }
        echo '</span>';
        echo '<span class="lab-awards-body-col">';
        $parts = array();
        if ( ! empty( $it->journal_name ) ) {
            $parts[] = '<em>' . esc_html( $it->journal_name ) . '</em>';
        }
        if ( ! empty( $it->pub_year ) ) {
            $parts[] = '(' . esc_html( $it->pub_year ) . ')';
        }
        echo implode( ', ', $parts );
        $awardee_name = ! empty( $it->awardee ) ? $it->awardee : $it->authors;
        if ( ! empty( $awardee_name ) ) {
            echo ' <span class="lab-ach-awardee">[受賞者：' . esc_html( $awardee_name ) . ']</span>';
        }
        echo '</span>';
        echo '</li>';
    }
    echo '</ol>';

    return ob_get_clean();
}
add_shortcode( 'lab_awards', 'lam_awards_shortcode' );

/* ============================================================
 * フロントエンド CSS/JS
 * ============================================================ */
function lam_enqueue_frontend() {
    global $post;
    if ( ! is_a( $post, 'WP_Post' ) ) {
        return;
    }
    if ( ! has_shortcode( $post->post_content, 'lab_achievements' ) && ! has_shortcode( $post->post_content, 'lab_awards' ) ) {
        return;
    }

    wp_register_style( 'lab-achievements-front', false );
    wp_enqueue_style( 'lab-achievements-front' );
    wp_add_inline_style( 'lab-achievements-front', '
/* Lab Achievements Manager */
.lab-achievements-container {
    max-width: 100%;
    text-align: left;
}
.lab-achievements-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 10px;
    padding: 20px;
    background: #f8f9fa;
    border-radius: 12px;
}
.lab-achievements-year-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 30px;
}
.lab-achievements-year-nav-link {
    display: inline-block;
    padding: 4px 12px;
    background: #e9ecef;
    color: #1a1a2e !important;
    border-radius: 4px;
    font-size: 0.9em;
    text-decoration: none !important;
    transition: all 0.2s ease;
}
.lab-achievements-year-nav-link:hover {
    background: #0f3460;
    color: #ffffff !important;
}
.lab-achievements-filters select {
    padding: 8px 15px;
    border: 2px solid #e9ecef;
    border-radius: 8px;
    font-size: 14px;
    color: #2d3436;
    background: #ffffff;
    cursor: pointer;
    transition: all 0.3s ease;
}
.lab-achievements-filters select:focus {
    border-color: #e94560;
    outline: none;
    box-shadow: 0 0 0 3px rgba(233, 69, 96, 0.15);
}
.lab-ach-award-filter {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 14px;
    color: #2d3436;
    cursor: pointer;
}
/* トグル */
.lab-achievements-year-details {
    margin: 10px 0;
}
.lab-achievements-year-heading {
    background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
    color: #ffffff !important;
    padding: 4px 12px !important;
    border-radius: 4px !important;
    border: none !important;
    font-weight: 600 !important;
    font-size: 0.95em;
    cursor: pointer;
    list-style: none;
}
.lab-achievements-year-heading::-webkit-details-marker {
    display: none;
}
.lab-achievements-year-heading::before {
    content: "\25B6";
    display: inline-block;
    margin-right: 10px;
    font-size: 0.7em;
    transition: transform 0.2s ease;
}
details[open] > .lab-achievements-year-heading::before {
    transform: rotate(90deg);
}
.lab-achievements-type-heading {
    color: #1a1a2e !important;
    border-left: 4px solid #e94560 !important;
    border-top: none !important;
    border-right: none !important;
    border-bottom: none !important;
    background: transparent !important;
    padding: 4px 0 4px 12px !important;
    margin: 12px 0 6px !important;
    font-weight: 600 !important;
    font-size: 1em;
}
.lab-achievements-list {
    list-style: decimal;
    padding-left: 2em;
    margin: 0 0 8px 0;
}
.lab-achievement-item {
    padding: 1px 0;
    border: none !important;
    border-bottom: none !important;
    line-height: 1.4;
    font-size: 0.9em;
    color: #2d3436;
}
.lab-ach-award {
    display: inline-block !important;
    background: #e94560 !important;
    color: #ffffff !important;
    padding: 1px 10px !important;
    border-radius: 50px !important;
    font-size: 0.75em !important;
    font-weight: 500 !important;
    margin-left: 5px !important;
    vertical-align: middle !important;
    line-height: 1.6 !important;
    text-decoration: none !important;
    border: none !important;
}
.lab-ach-doi,
.lab-ach-link {
    color: #0f3460 !important;
    font-size: 0.85em;
    text-decoration: underline !important;
    margin-left: 3px;
}
.lab-ach-doi:hover,
.lab-ach-link:hover {
    color: #e94560 !important;
}
.lab-ach-notes {
    color: #636e72;
    font-size: 0.9em;
}
.lab-achievement-awarded {
    background: none;
}
.lab-awards-list {
    list-style: decimal;
    padding-left: 2em;
    margin: 0;
    text-align: left;
}
.lab-awards-item {
    display: flex !important;
    align-items: center !important;
    gap: 8px !important;
    padding: 0;
    line-height: 1.2;
    font-size: 0.8em;
    color: #2d3436;
}
.lab-awards-badge-col {
    flex: 0 0 150px;
    min-width: 150px;
    max-width: 150px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.lab-awards-body-col {
    flex: 1 1 auto;
}
.lab-awards-item .lab-ach-award {
    background: #f8d7da !important;
    color: #842029 !important;
    font-size: 0.75em !important;
    padding: 1px 8px !important;
    white-space: normal !important;
    word-break: break-word !important;
    max-width: 150px !important;
    text-align: center !important;
    border-radius: 5px !important;
    line-height: 1.1 !important;
    min-height: 2.2em !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    box-sizing: border-box !important;
    width: 100% !important;
}
.lab-ach-awardee {
    color: #2563eb !important;
    font-size: 1em !important;
    vertical-align: middle !important;
}
.lab-ach-flat-filter {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 14px;
    color: #2d3436;
    cursor: pointer;
}
.lam-hidden {
    display: none !important;
}
@media (max-width: 1023px) {
    .lab-achievements-filters {
        flex-direction: column;
    }
    .lab-achievements-filters select {
        width: 100%;
    }
    .lab-achievements-year-heading {
        font-size: 1.1em;
        padding: 12px 15px !important;
    }
}
/* Cocoon モバイルメニューオーバーレイ修正 */
#navi-menu-close,
#sidebar-menu-close,
#search-menu-close,
#share-menu-close,
#follow-menu-close {
    pointer-events: none !important;
}
#navi-menu-input:checked ~ #navi-menu-close,
#sidebar-menu-input:checked ~ #sidebar-menu-close,
#search-menu-input:checked ~ #search-menu-close,
#share-menu-input:checked ~ #share-menu-close,
#follow-menu-input:checked ~ #follow-menu-close {
    pointer-events: auto !important;
}
    ' );

    wp_register_script( 'lab-achievements-front', '', array(), false, true );
    wp_enqueue_script( 'lab-achievements-front' );
    wp_add_inline_script( 'lab-achievements-front', '
(function(){
    var yearSel  = document.getElementById("lab-ach-year-filter");
    var typeSel  = document.getElementById("lab-ach-type-filter");
    var awardChk = document.getElementById("lab-ach-award-filter");
    var flatChk  = document.getElementById("lab-ach-flat-filter");
    if (!yearSel && !typeSel && !awardChk && !flatChk) return;

    var yearNav = document.querySelector(".lab-achievements-year-nav");
    var yearNavLinks = yearNav ? yearNav.querySelectorAll(".lab-achievements-year-nav-link") : [];
    var yearGroupedView = document.querySelectorAll(".lab-achievements-year-group");
    var flatView = document.querySelector(".lab-achievements-flat-view");

    function doFilter(){
        var fy = yearSel ? yearSel.value : "";
        var ft = typeSel ? typeSel.value : "";
        var fa = awardChk ? awardChk.checked : false;
        var isFlat = flatChk ? flatChk.checked : false;

        // フラット表示と年度表示の切替
        if (isFlat) {
            yearGroupedView.forEach(function(yg){ yg.classList.add("lam-hidden"); });
            if (flatView) flatView.classList.remove("lam-hidden");
            if (yearNav) yearNav.classList.add("lam-hidden");
            if (yearSel) { yearSel.value = ""; yearSel.disabled = true; }
        } else {
            if (flatView) flatView.classList.add("lam-hidden");
            if (yearSel) yearSel.disabled = false;
        }

        // フィルタ対象のビューを選択
        var targetContainer = isFlat && flatView ? flatView : null;

        if (!isFlat) {
            // --- 年度グループ表示のフィルタ ---
            var visibleYears = {};
            yearGroupedView.forEach(function(yg){
                var year = yg.getAttribute("data-year");
                if (fy && year !== fy) {
                    yg.classList.add("lam-hidden");
                } else {
                    yg.classList.remove("lam-hidden");
                    var sections = yg.querySelectorAll(".lab-achievements-type-section");
                    var visibleSections = 0;
                    sections.forEach(function(sec){
                        if (ft && sec.getAttribute("data-type") !== ft) {
                            sec.classList.add("lam-hidden");
                        } else {
                            sec.classList.remove("lam-hidden");
                            var heading = sec.querySelector(".lab-achievements-type-heading");
                            if (heading) {
                                if (ft) { heading.classList.add("lam-hidden"); }
                                else    { heading.classList.remove("lam-hidden"); }
                            }
                            var items = sec.querySelectorAll(".lab-achievement-item");
                            var visibleItems = 0;
                            items.forEach(function(item){
                                if (fa && item.getAttribute("data-awarded") !== "1") {
                                    item.classList.add("lam-hidden");
                                } else {
                                    item.classList.remove("lam-hidden");
                                    visibleItems++;
                                }
                            });
                            if (visibleItems > 0) {
                                visibleSections++;
                            } else {
                                sec.classList.add("lam-hidden");
                            }
                        }
                    });
                    if (visibleSections === 0) {
                        yg.classList.add("lam-hidden");
                    } else {
                        visibleYears[year] = true;
                    }
                }
            });

            if (yearNav) {
                if (fy) {
                    yearNav.classList.add("lam-hidden");
                } else {
                    yearNav.classList.remove("lam-hidden");
                    yearNavLinks.forEach(function(link){
                        var href = link.getAttribute("href");
                        var y = href.replace("#lab-ach-year-", "");
                        link.style.display = visibleYears[y] ? "" : "none";
                    });
                }
            }
        } else if (targetContainer) {
            // --- フラット表示のフィルタ ---
            var sections = targetContainer.querySelectorAll(".lab-achievements-type-section");
            sections.forEach(function(sec){
                if (ft && sec.getAttribute("data-type") !== ft) {
                    sec.classList.add("lam-hidden");
                } else {
                    sec.classList.remove("lam-hidden");
                    var heading = sec.querySelector(".lab-achievements-type-heading");
                    if (heading) {
                        if (ft) { heading.classList.add("lam-hidden"); }
                        else    { heading.classList.remove("lam-hidden"); }
                    }
                    var items = sec.querySelectorAll(".lab-achievement-item");
                    var visibleItems = 0;
                    items.forEach(function(item){
                        if (fa && item.getAttribute("data-awarded") !== "1") {
                            item.classList.add("lam-hidden");
                        } else {
                            item.classList.remove("lam-hidden");
                            visibleItems++;
                        }
                    });
                    if (visibleItems === 0) {
                        sec.classList.add("lam-hidden");
                    }
                }
            });
        }
    }

    // --- URL クエリパラメタとの同期 ---
    // 対応パラメタ: lam_year, lam_type, lam_awarded (1), lam_flat (0 で年度区切りあり)
    // デフォルトは年度区切りなし（lam_flat=1 相当）
    function applyParamsFromUrl(){
        var params;
        try { params = new URLSearchParams(window.location.search); } catch (e) { return; }
        var v;
        if (yearSel && (v = params.get("lam_year")) !== null) {
            yearSel.value = v;
            // 年度指定があれば年度区切りありに切り替える（lam_flat の明示指定が優先）
            if (flatChk && yearSel.value !== "" && params.get("lam_flat") === null) {
                flatChk.checked = false;
            }
        }
        if (typeSel && (v = params.get("lam_type")) !== null) {
            typeSel.value = v;
        }
        if (awardChk && (v = params.get("lam_awarded")) !== null) {
            awardChk.checked = (v === "1" || v === "true");
        }
        if (flatChk && (v = params.get("lam_flat")) !== null) {
            flatChk.checked = !(v === "0" || v === "false");
        }
    }

    function syncUrl(){
        if (!window.history || !window.history.replaceState) return;
        var params;
        try { params = new URLSearchParams(window.location.search); } catch (e) { return; }
        var fy = yearSel ? yearSel.value : "";
        var ft = typeSel ? typeSel.value : "";
        var fa = awardChk ? awardChk.checked : false;
        var isFlat = flatChk ? flatChk.checked : false;
        if (fy && !isFlat) { params.set("lam_year", fy); } else { params.delete("lam_year"); }
        if (ft)     { params.set("lam_type", ft); }   else { params.delete("lam_type"); }
        if (fa)     { params.set("lam_awarded", "1"); } else { params.delete("lam_awarded"); }
        if (isFlat) { params.delete("lam_flat"); }    else { params.set("lam_flat", "0"); }
        var qs = params.toString();
        var url = window.location.pathname + (qs ? "?" + qs : "") + window.location.hash;
        window.history.replaceState(null, "", url);
    }

    function onChange(){
        doFilter();
        syncUrl();
    }

    if (yearSel)  yearSel.addEventListener("change", onChange);
    if (typeSel)  typeSel.addEventListener("change", onChange);
    if (awardChk) awardChk.addEventListener("change", onChange);
    if (flatChk)  flatChk.addEventListener("change", onChange);

    // 初期表示: URL パラメタを UI に反映してフィルタ適用
    applyParamsFromUrl();
    doFilter();
})();
    ' );
}
add_action( 'wp_enqueue_scripts', 'lam_enqueue_frontend' );

/* ============================================================
 * 管理画面CSS
 * ============================================================ */
function lam_admin_styles( $hook ) {
    if ( strpos( $hook, 'lab-achievements' ) === false ) {
        return;
    }
    echo '<style>
    .form-table th { width: 180px; }
    .wp-list-table .column-cb { width: 30px; }
    .wp-list-table .column-is_awarded { width: 50px; text-align: center; }
    .wp-list-table .column-sort_order { width: 70px; }
    .wp-list-table .column-fiscal_year { width: 90px; }
    .wp-list-table .column-pub_date { width: 80px; white-space: nowrap; }
    .wp-list-table .column-achievement_type { width: 170px; }
    </style>';
}
add_action( 'admin_head', 'lam_admin_styles' );

/* ============================================================
 * GitHub リリースベースの自動アップデーター（管理画面のみ）
 * ============================================================ */
if ( is_admin() ) {
    require_once __DIR__ . '/includes/class-lam-github-updater.php';
    new LAM_GitHub_Updater( LAM_PLUGIN_FILE, LAM_GITHUB_OWNER, LAM_GITHUB_REPO, LAM_PLUGIN_SLUG );
}

/* ============================================================
 * アンインストール用（deactivation ではテーブルは残す）
 * ============================================================ */
// テーブルを削除したい場合は uninstall.php を作成するか
// register_uninstall_hook を使用
