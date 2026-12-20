<?php
// Zabezpieczenie - blokuje bezpośredni dostęp do pliku przez URL
if ( ! defined( 'ABSPATH' ) ) exit;

// register_activation_hook odpala mp_aktywacja() tylko raz - w momencie włączenia wtyczki
// register_deactivation_hook odpala mp_dezaktywacja() przy wyłączeniu
// Używamy MP_PLIK zamiast __FILE__ bo hooki muszą wskazywać na główny plik wtyczki
register_activation_hook( MP_PLIK, 'mp_aktywacja' );
register_deactivation_hook( MP_PLIK, 'mp_dezaktywacja' );

function mp_aktywacja() {
    mp_utworz_lub_zaktualizuj_tabele();

    // Rejestrujemy zadanie crona tylko jeśli jeszcze nie istnieje (żeby nie dublować)
    if ( ! wp_next_scheduled( 'mp_cron' ) ) {
        wp_schedule_event( time(), 'every_five_minutes', 'mp_cron' );
    }

    update_option( 'mp_db_wersja', MP_DB_WERSJA );
}

add_action( 'plugins_loaded', 'mp_sprawdz_wersje_bazy' );
function mp_sprawdz_wersje_bazy() {
    if ( get_option( 'mp_db_wersja' ) !== MP_DB_WERSJA ) {
        mp_aktywacja();
        mp_zasiej_historie_cen();
    }
}

function mp_utworz_lub_zaktualizuj_tabele() {
    global $wpdb;
    $tabela_promocji = $wpdb->prefix . MP_TABELA; // $wpdb->prefix to zazwyczaj "wp_", więc tabela to "wp_mp_promocje"
    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $charset         = $wpdb->get_charset_collate(); // pobiera kodowanie znaków z ustawień WordPressa (np. utf8mb4)

    // Tworzymy tabelę jeśli nie istnieje - przechowuje wszystkie promocje
    $sql_promocje = "CREATE TABLE {$tabela_promocji} (
        id               INT(11)        NOT NULL AUTO_INCREMENT,
        product_id       BIGINT(20)     NOT NULL,
        discount_percent DECIMAL(5,2)   NOT NULL,
        start_date       DATETIME       NOT NULL,
        end_date         DATETIME       NOT NULL,
        base_price       DECIMAL(10,2)  DEFAULT NULL,
        sale_price       DECIMAL(10,2)  DEFAULT NULL,
        status           VARCHAR(20)    DEFAULT 'scheduled',
        created_at       DATETIME       DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY product_id (product_id),
        KEY status     (status)
    ) {$charset};";

    $sql_historia = "CREATE TABLE {$tabela_historii} (
        id          BIGINT(20)     NOT NULL AUTO_INCREMENT,
        product_id  BIGINT(20)     NOT NULL,
        price       DECIMAL(10,2)  NOT NULL,
        recorded_at DATETIME       NOT NULL,
        source      VARCHAR(40)    DEFAULT 'manual',
        promo_id    INT(11)        DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY product_recorded (product_id, recorded_at),
        KEY recorded_at (recorded_at)
    ) {$charset};";

    // dbDelta to wordpressowa funkcja do tworzenia/aktualizowania tabel - lepsza niż zwykłe CREATE TABLE
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql_promocje );
    dbDelta( $sql_historia );
}

function mp_zasiej_historie_cen() {
    global $wpdb;

    if ( ! function_exists( 'wc_get_products' ) ) {
        return;
    }

    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $ile             = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tabela_historii}" );

    if ( $ile > 0 ) {
        return;
    }

    $produkty = wc_get_products(
        [
            'limit'  => -1,
            'status' => [ 'publish', 'private' ],
            'return' => 'ids',
        ]
    );

    foreach ( $produkty as $product_id ) {
        $cena = get_post_meta( $product_id, '_price', true );

        if ( $cena === '' ) {
            $cena = get_post_meta( $product_id, '_regular_price', true );
        }

        if ( $cena !== '' ) {
            mp_zapisz_historie_ceny( $product_id, $cena, 'seed' );
        }
    }
}

function mp_dezaktywacja() {
    // Usuwamy zaplanowane zadanie crona - bez tego zostałoby w bazie i wywoływało błędy
    wp_clear_scheduled_hook( 'mp_cron' );
}

// WordPress nie ma domyślnego interwału "co 5 minut", więc dodajemy własny przez filtr cron_schedules
add_filter( 'cron_schedules', 'mp_dodaj_cron_interwal' );
function mp_dodaj_cron_interwal( $harmonogram ) {
    $harmonogram['every_five_minutes'] = [
        'interval' => 300, // czas w sekundach (5 * 60 = 300)
        'display'  => 'Co 5 minut',
    ];
    return $harmonogram;
}

// Główna funkcja crona - odpala się automatycznie co 5 minut
// Sprawdza które promocje powinny się zacząć i które powinny się skończyć
add_action( 'mp_cron', 'mp_przetworz_promocje' );

function mp_wyczysc_cache_po_zmianie_promocji( $product_id = 0, $powod = '' ) {
    static $wyczyszczone_produkty = [];
    static $pelny_cache_wyczyszczony = false;

    $product_id = absint( $product_id );
    $powod      = sanitize_key( $powod );
    $klucz      = $product_id . '|' . $powod;

    if ( isset( $wyczyszczone_produkty[ $klucz ] ) ) {
        return;
    }

    $wyczyszczone_produkty[ $klucz ] = true;

    if ( $product_id ) {
        clean_post_cache( $product_id );

        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients( $product_id );
        }

        do_action( 'litespeed_purge_post', $product_id );

        $product_url = get_permalink( $product_id );
        if ( $product_url ) {
            do_action( 'litespeed_purge_url', $product_url );
        }
    }

    do_action( 'litespeed_purge_posttype', 'product' );

    if ( function_exists( 'wc_get_page_id' ) ) {
        $shop_id = wc_get_page_id( 'shop' );

        if ( $shop_id && $shop_id > 0 ) {
            do_action( 'litespeed_purge_post', $shop_id );

            $shop_url = get_permalink( $shop_id );
            if ( $shop_url ) {
                do_action( 'litespeed_purge_url', $shop_url );
            }
        }
    }

    if ( ! $pelny_cache_wyczyszczony && apply_filters( 'mp_litespeed_purge_all_on_promo_change', true, $product_id, $powod ) ) {
        do_action( 'litespeed_purge_all' );
        $pelny_cache_wyczyszczony = true;
    }
}

function mp_przetworz_promocje() {
    global $wpdb;
    $tabela = $wpdb->prefix . MP_TABELA;
    $teraz  = current_time( 'mysql' ); // czas w strefie czasowej ustawionej w WordPressie

    // Szukamy promocji które są zaplanowane i już powinny być aktywne
    $do_aktywacji = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$tabela} WHERE status = 'scheduled' AND start_date <= %s AND end_date > %s",
            $teraz, $teraz
        )
    );
    foreach ( $do_aktywacji as $promocja ) {
        $cena_przed_promocja = get_post_meta( $promocja->product_id, '_price', true );

        if ( $cena_przed_promocja !== '' ) {
            mp_zapisz_historie_ceny( $promocja->product_id, $cena_przed_promocja, 'promo_reference', $promocja->id, date( 'Y-m-d H:i:s', strtotime( $promocja->start_date ) - 1 ) );
        }

        mp_ustaw_cene_promo( $promocja->product_id, $promocja->sale_price, $promocja->id );
        $wpdb->update( $tabela, [ 'status' => 'active' ], [ 'id' => $promocja->id ] );
        mp_wyczysc_cache_po_zmianie_promocji( $promocja->product_id, 'promo_activated' );
    }

    // Szukamy promocji które są aktywne ale już się skończyły
    $do_wygaszenia = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$tabela} WHERE status = 'active' AND end_date <= %s",
            $teraz
        )
    );
    foreach ( $do_wygaszenia as $promocja ) {
        mp_przywroc_cene( $promocja->product_id );
        $wpdb->update( $tabela, [ 'status' => 'expired' ], [ 'id' => $promocja->id ] );
        mp_wyczysc_cache_po_zmianie_promocji( $promocja->product_id, 'promo_expired' );
    }
}

function mp_zapisz_historie_ceny( $product_id, $price, $source = 'manual', $promo_id = null, $recorded_at = null ) {
    global $wpdb;

    $product_id = absint( $product_id );
    $price      = function_exists( 'wc_format_decimal' )
        ? wc_format_decimal( $price, 2 )
        : number_format( (float) str_replace( ',', '.', $price ), 2, '.', '' );

    if ( ! $product_id || $price === '' || (float) $price < 0 ) {
        return false;
    }

    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $recorded_at     = $recorded_at ?: current_time( 'mysql' );
    $source          = sanitize_key( $source );
    $promo_id        = $promo_id ? absint( $promo_id ) : null;

    $ostatni = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT price, recorded_at FROM {$tabela_historii}
             WHERE product_id = %d
             ORDER BY recorded_at DESC, id DESC
             LIMIT 1",
            $product_id
        )
    );

    if ( $ostatni && (float) $ostatni->price === (float) $price && abs( strtotime( $recorded_at ) - strtotime( $ostatni->recorded_at ) ) < 60 ) {
        return false;
    }

    return $wpdb->insert(
        $tabela_historii,
        [
            'product_id'  => $product_id,
            'price'       => $price,
            'recorded_at' => $recorded_at,
            'source'      => $source,
            'promo_id'    => $promo_id,
        ],
        [ '%d', '%f', '%s', '%s', '%d' ]
    );
}

add_action( 'added_post_meta', 'mp_zapisz_historie_przy_zmianie_ceny', 10, 4 );
add_action( 'updated_post_meta', 'mp_zapisz_historie_przy_zmianie_ceny', 10, 4 );
add_filter( 'update_post_metadata', 'mp_zapisz_historie_przed_zmiana_ceny', 10, 5 );

function mp_wyczysc_nieaktywna_flage_promocji_przy_recznej_zmianie( $product_id ) {
    if ( ! get_post_meta( $product_id, '_mp_aktywna', true ) ) {
        return;
    }

    if ( function_exists( 'mp_aktywna_promocja' ) && mp_aktywna_promocja( $product_id ) ) {
        return;
    }

    delete_post_meta( $product_id, '_mp_aktywna' );
    delete_post_meta( $product_id, '_mp_poprzednia_price' );
    delete_post_meta( $product_id, '_mp_poprzednia_sale_price' );
}

function mp_zapisz_historie_przed_zmiana_ceny( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
    if ( ! in_array( $meta_key, [ '_price', '_regular_price', '_sale_price' ], true ) || ! in_array( get_post_type( $object_id ), [ 'product', 'product_variation' ], true ) ) {
        return $check;
    }

    if ( is_admin() && ! wp_doing_ajax() ) {
        mp_wyczysc_nieaktywna_flage_promocji_przy_recznej_zmianie( $object_id );
    }

    if ( $meta_key !== '_price' ) {
        return $check;
    }

    $stara_cena = get_post_meta( $object_id, '_price', true );

    if ( $stara_cena !== '' && abs( (float) $stara_cena - (float) $meta_value ) >= 0.01 ) {
        mp_zapisz_historie_ceny( $object_id, $stara_cena, 'before_price_meta' );
    }

    return $check;
}

function mp_zapisz_historie_przy_zmianie_ceny( $meta_id, $object_id, $meta_key, $meta_value ) {
    if ( $meta_key !== '_price' || ! in_array( get_post_type( $object_id ), [ 'product', 'product_variation' ], true ) ) {
        return;
    }

    if ( $meta_value !== '' ) {
        mp_zapisz_historie_ceny( $object_id, $meta_value, 'price_meta' );
    }
}

// Ustawia cenę promocyjną bezpośrednio w meta danych produktu WooCommerce
function mp_ustaw_cene_promo( $product_id, $cena_promo, $promo_id = null ) {
    $aktualna_cena = get_post_meta( $product_id, '_price', true );
    if ( $aktualna_cena !== '' ) {
        mp_zapisz_historie_ceny( $product_id, $aktualna_cena, 'before_promo', $promo_id );
    }

    if ( ! get_post_meta( $product_id, '_mp_aktywna', true ) ) {
        update_post_meta( $product_id, '_mp_poprzednia_price', $aktualna_cena );
        update_post_meta( $product_id, '_mp_poprzednia_sale_price', get_post_meta( $product_id, '_sale_price', true ) );
    }

    update_post_meta( $product_id, '_sale_price', $cena_promo );
    update_post_meta( $product_id, '_price',      $cena_promo ); // _price to aktualnie wyświetlana cena
    update_post_meta( $product_id, '_mp_aktywna', 1 );           // flaga - oznacza że ten produkt jest zarządzany przez nas
    mp_wyczysc_cache_po_zmianie_promocji( $product_id, 'promo_price_set' );

    if ( function_exists( 'wc_delete_product_transients' ) ) {
        wc_delete_product_transients( $product_id ); // czyści cache produktu żeby cena się odświeżyła
    }
}

// Przywraca oryginalną cenę po zakończeniu promocji
function mp_przywroc_cene( $product_id ) {
    $cena_regularna = get_post_meta( $product_id, '_regular_price', true );
    $aktualna_cena  = get_post_meta( $product_id, '_price', true );
    $poprzednia_cena_podstawowa = get_post_meta( $product_id, '_mp_poprzednia_price', true );
    $poprzednia_cena_promocyjna = get_post_meta( $product_id, '_mp_poprzednia_sale_price', true );

    if ( $aktualna_cena !== '' ) {
        mp_zapisz_historie_ceny( $product_id, $aktualna_cena, 'before_restore' );
    }

    if ( $poprzednia_cena_promocyjna !== '' ) {
        update_post_meta( $product_id, '_sale_price', $poprzednia_cena_promocyjna );
    } else {
        delete_post_meta( $product_id, '_sale_price' );
    }

    delete_post_meta( $product_id, '_mp_aktywna' ); // usuwamy flagę - produkt nie jest już zarządzany przez nas
    delete_post_meta( $product_id, '_mp_poprzednia_price' );
    delete_post_meta( $product_id, '_mp_poprzednia_sale_price' );
    update_post_meta( $product_id, '_price', $poprzednia_cena_podstawowa !== '' ? $poprzednia_cena_podstawowa : $cena_regularna );

    mp_wyczysc_cache_po_zmianie_promocji( $product_id, 'promo_price_restored' );

    if ( function_exists( 'wc_delete_product_transients' ) ) {
        wc_delete_product_transients( $product_id );
    }
}
