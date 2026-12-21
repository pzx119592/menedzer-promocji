<?php
// Zabezpieczenie - blokuje bezpośredni dostęp do pliku przez URL
if ( ! defined( 'ABSPATH' ) ) exit;

// Globalna tablica która przechowuje wyniki zapytań na czas jednego requestu HTTP.
// Dzięki temu jeśli ta sama funkcja zostanie wywołana kilka razy dla tego samego produktu
// (np. raz przy wyświetlaniu ceny, raz przy ikonce), nie robimy wielu zapytań do bazy.
$mp_cache = [];

function mp_aktywna_promocja( $product_id ) {
    global $wpdb, $mp_cache;

    // Jeśli mamy już wynik dla tego produktu w cache - zwracamy go od razu
    if ( array_key_exists( $product_id, $mp_cache ) ) {
        return $mp_cache[ $product_id ];
    }

    $tabela = $wpdb->prefix . MP_TABELA;
    $teraz  = current_time( 'mysql' );

    // Szukamy aktywnej promocji dla tego produktu w tej chwili
    // ORDER BY id DESC LIMIT 1 - na wypadek gdyby jakimś cudem były dwie (bierzemy nowszą)
    $promocja = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM {$tabela}
             WHERE product_id = %d
               AND status IN ('active', 'scheduled')
               AND start_date <= %s
               AND end_date   >  %s
             ORDER BY id DESC LIMIT 1",
            $product_id, $teraz, $teraz
        )
    );

    $mp_cache[ $product_id ] = $promocja;
    return $promocja;
}

// Filtry WooCommerce - przechwytują cenę produktu i podmieniają ją jeśli jest aktywna promocja.
// To ważne bo cron odpala się co 5 minut - przez ten czas filtry gwarantują że cena jest już poprawna
// nawet jeśli cron jeszcze nie zdążył zaktualizować meta danych produktu.
add_filter( 'woocommerce_product_get_price',      'mp_filtr_ceny',      10, 2 );
add_filter( 'woocommerce_product_get_sale_price', 'mp_filtr_ceny_promo', 10, 2 );
add_filter( 'woocommerce_product_is_on_sale',     'mp_filtr_czy_promocja', 10, 2 );

function mp_pomin_filtry_cen_w_adminie() {
    return is_admin() && ! wp_doing_ajax();
}

function mp_filtr_ceny( $cena, $produkt ) {
    if ( mp_pomin_filtry_cen_w_adminie() ) {
        return $cena;
    }

    $promocja = mp_aktywna_promocja( $produkt->get_id() );
    if ( $promocja ) {
        return $promocja->sale_price;
    }
    // Jeśli produkt był zarządzany przez nas ale promocja właśnie wygasła a cron jeszcze nie odpalił,
    // wymuszamy poprzednią cenę z bazy żeby nie pokazywała się stara cena promo
    if ( get_post_meta( $produkt->get_id(), '_mp_aktywna', true ) ) {
        $cena_poprzednia = get_post_meta( $produkt->get_id(), '_mp_poprzednia_price', true );
        if ( $cena_poprzednia !== '' ) {
            return $cena_poprzednia;
        }

        $cena_regularna = get_post_meta( $produkt->get_id(), '_regular_price', true );
        return $cena_regularna ?: $cena;
    }
    return $cena;
}

function mp_filtr_ceny_promo( $cena, $produkt ) {
    if ( mp_pomin_filtry_cen_w_adminie() ) {
        return $cena;
    }

    $promocja = mp_aktywna_promocja( $produkt->get_id() );
    if ( $promocja ) {
        return $promocja->sale_price;
    }
    if ( get_post_meta( $produkt->get_id(), '_mp_aktywna', true ) ) {
        $poprzednia_cena_promocyjna = get_post_meta( $produkt->get_id(), '_mp_poprzednia_sale_price', true );
        if ( $poprzednia_cena_promocyjna !== '' ) {
            return $poprzednia_cena_promocyjna;
        }

        return ''; // brak ceny promocyjnej - promocja wygasła
    }
    return $cena;
}

function mp_filtr_czy_promocja( $czy_promocja, $produkt ) {
    if ( mp_pomin_filtry_cen_w_adminie() ) {
        return $czy_promocja;
    }

    $promocja = mp_aktywna_promocja( $produkt->get_id() );
    if ( $promocja ) {
        return true;
    }
    if ( get_post_meta( $produkt->get_id(), '_mp_aktywna', true ) ) {
        $poprzednia_cena_promocyjna = get_post_meta( $produkt->get_id(), '_mp_poprzednia_sale_price', true );
        if ( $poprzednia_cena_promocyjna !== '' ) {
            return true;
        }

        return false; // promocja wygasła, nie pokazuj jako "w promocji"
    }
    return $czy_promocja;
}

function mp_liczba_ogladajacych_promocje( $product_id, $promo_id ) {
    $klucz = 'mp_viewers_' . absint( $promo_id ) . '_' . absint( $product_id );
    $dane  = get_transient( $klucz );

    if ( ! is_array( $dane ) ) {
        return 0;
    }

    $teraz     = time();
    $aktywne   = array_filter(
        $dane,
        function ( $ostatnia_aktywnosc ) use ( $teraz ) {
            return ( $teraz - (int) $ostatnia_aktywnosc ) <= 60;
        }
    );

    return count( $aktywne );
}

function mp_id_odwiedzajacego_promocje() {
    $nazwa_cookie = 'mp_promo_vid';

    if ( ! empty( $_COOKIE[ $nazwa_cookie ] ) ) {
        return sanitize_text_field( wp_unslash( $_COOKIE[ $nazwa_cookie ] ) );
    }

    $visitor_id = wp_generate_uuid4();

    if ( ! headers_sent() ) {
        setcookie(
            $nazwa_cookie,
            $visitor_id,
            time() + DAY_IN_SECONDS,
            defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
            defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
            is_ssl(),
            true
        );
    }

    $_COOKIE[ $nazwa_cookie ] = $visitor_id;
    return $visitor_id;
}

function mp_zarejestruj_ogladanie_promocji( $product_id, $promo_id ) {
    $product_id  = absint( $product_id );
    $promo_id    = absint( $promo_id );
    $visitor_id  = mp_id_odwiedzajacego_promocje();
    $klucz       = 'mp_viewers_' . $promo_id . '_' . $product_id;
    $dane        = get_transient( $klucz );
    $teraz       = time();

    if ( ! is_array( $dane ) ) {
        $dane = [];
    }

    foreach ( $dane as $id => $ostatnia_aktywnosc ) {
        if ( ( $teraz - (int) $ostatnia_aktywnosc ) > 60 ) {
            unset( $dane[ $id ] );
        }
    }

    $dane[ $visitor_id ] = $teraz;
    set_transient( $klucz, $dane, 2 * MINUTE_IN_SECONDS );

    return count( $dane );
}

function mp_liczba_kupionych_w_promocji( $promocja ) {
    if ( ! function_exists( 'wc_get_orders' ) || empty( $promocja->id ) ) {
        return 0;
    }

    $cache_key = 'mp_sold_promo_' . absint( $promocja->id );
    $z_cache   = get_transient( $cache_key );

    if ( false !== $z_cache ) {
        return (int) $z_cache;
    }

    $product_id = absint( $promocja->product_id );
    $strefa_czasowa = new DateTimeZone( wp_timezone_string() );
    $data_startu    = new DateTime( $promocja->start_date, $strefa_czasowa );
    $data_konca     = new DateTime( $promocja->end_date, $strefa_czasowa );
    $start_ts       = $data_startu->getTimestamp();
    $end_ts         = min( $data_konca->getTimestamp(), current_time( 'timestamp' ) );

    if ( ! $product_id || ! $start_ts || ! $end_ts || $end_ts <= $start_ts ) {
        return 0;
    }

    $statusy = function_exists( 'wc_get_is_paid_statuses' )
        ? wc_get_is_paid_statuses()
        : [ 'processing', 'completed' ];

    $statusy = apply_filters( 'mp_promo_sold_order_statuses', $statusy, $promocja );
    $orders  = wc_get_orders(
        [
            'limit'        => -1,
            'return'       => 'ids',
            'status'       => $statusy,
            'date_created' => $start_ts . '...' . $end_ts,
        ]
    );

    $kupiono = 0;

    foreach ( $orders as $order_id ) {
        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            continue;
        }

        foreach ( $order->get_items() as $item ) {
            $item_product_id   = absint( $item->get_product_id() );
            $item_variation_id = absint( $item->get_variation_id() );

            if ( $item_product_id === $product_id || $item_variation_id === $product_id ) {
                $kupiono += (int) $item->get_quantity();
            }
        }
    }

    set_transient( $cache_key, $kupiono, 30 );
    return $kupiono;
}

add_action( 'wp_ajax_mp_promo_stats', 'mp_ajax_promo_stats' );
add_action( 'wp_ajax_nopriv_mp_promo_stats', 'mp_ajax_promo_stats' );

function mp_ajax_promo_stats() {
    if ( ! check_ajax_referer( 'mp_promo_stats', 'nonce', false ) ) {
        wp_send_json_error( [ 'message' => 'Nieprawidłowy token.' ], 403 );
    }

    $product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
    $promo_id   = isset( $_POST['promo_id'] ) ? absint( wp_unslash( $_POST['promo_id'] ) ) : 0;
    $promocja   = $product_id ? mp_aktywna_promocja( $product_id ) : null;

    if ( ! $promocja || absint( $promocja->id ) !== $promo_id ) {
        wp_send_json_success(
            [
                'active'  => false,
                'viewers' => 0,
                'sold'    => 0,
            ]
        );
    }

    nocache_headers();

    $viewers = mp_zarejestruj_ogladanie_promocji( $product_id, $promo_id );
    $sold    = mp_liczba_kupionych_w_promocji( $promocja );

    wp_send_json_success(
        [
            'active'  => true,
            'viewers' => $viewers,
            'sold'    => $sold,
        ]
    );
}

function mp_pobierz_najnizsza_cene_przed_obnizka( $promocja ) {
    global $wpdb;

    if ( empty( $promocja->product_id ) || empty( $promocja->start_date ) ) {
        return null;
    }

    static $cache = [];

    $product_id       = absint( $promocja->product_id );
    $start_history_id = isset( $promocja->start_history_id ) ? absint( $promocja->start_history_id ) : 0;
    $wymuszona_cena   = isset( $promocja->omnibus_price ) ? (float) $promocja->omnibus_price : null;
    $cache_key        = absint( isset( $promocja->id ) ? $promocja->id : 0 ) . '|' . $product_id . '|' . $promocja->start_date . '|' . $start_history_id . '|' . $wymuszona_cena;
    $tabela_historii  = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $strefa_czasowa   = new DateTimeZone( wp_timezone_string() );
    $data_startu      = new DateTime( $promocja->start_date, $strefa_czasowa );
    $poczatek_okresu  = clone $data_startu;
    $poczatek_okresu->modify( '-30 days' );

    if ( array_key_exists( $cache_key, $cache ) ) {
        return $cache[ $cache_key ];
    }

    if ( $wymuszona_cena !== null && $wymuszona_cena > 0 ) {
        $cache[ $cache_key ] = [
            'price'        => $wymuszona_cena,
            'short_period' => false,
            'fallback'     => false,
        ];

        return $cache[ $cache_key ];
    }

    $produkt_utworzony = get_post_field( 'post_date', $product_id );
    $krotszy_okres     = false;

    if ( $produkt_utworzony ) {
        $data_utworzenia = new DateTime( $produkt_utworzony, $strefa_czasowa );

        if ( $data_utworzenia > $poczatek_okresu ) {
            $poczatek_okresu = $data_utworzenia;
            $krotszy_okres   = true;
        }
    }

    if ( $start_history_id ) {
        $najnizsza_w_okresie = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT MIN(price)
                 FROM {$tabela_historii}
                 WHERE product_id = %d
                   AND recorded_at >= %s
                   AND (
                        recorded_at < %s
                        OR (recorded_at = %s AND id < %d)
                   )",
                $product_id,
                $poczatek_okresu->format( 'Y-m-d H:i:s' ),
                $data_startu->format( 'Y-m-d H:i:s' ),
                $data_startu->format( 'Y-m-d H:i:s' ),
                $start_history_id
            )
        );
    } else {
        $najnizsza_w_okresie = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT MIN(price)
                 FROM {$tabela_historii}
                 WHERE product_id = %d
                   AND recorded_at >= %s
                   AND recorded_at < %s",
                $product_id,
                $poczatek_okresu->format( 'Y-m-d H:i:s' ),
                $data_startu->format( 'Y-m-d H:i:s' )
            )
        );
    }

    $cena_z_poczatku_okresu = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT price
             FROM {$tabela_historii}
             WHERE product_id = %d
               AND recorded_at < %s
             ORDER BY recorded_at DESC, id DESC
             LIMIT 1",
            $product_id,
            $poczatek_okresu->format( 'Y-m-d H:i:s' )
        )
    );

    $kandydaci = [];

    if ( $najnizsza_w_okresie !== null ) {
        $kandydaci[] = (float) $najnizsza_w_okresie;
    }

    if ( $cena_z_poczatku_okresu !== null ) {
        $kandydaci[] = (float) $cena_z_poczatku_okresu;
    }

    $najnizsza = ! empty( $kandydaci ) ? min( $kandydaci ) : null;
    $fallback = false;

    if ( $najnizsza === null ) {
        $najnizsza = isset( $promocja->base_price ) ? $promocja->base_price : get_post_meta( $product_id, '_regular_price', true );
        $fallback  = true;
    }

    if ( $najnizsza === '' || (float) $najnizsza <= 0 ) {
        $cache[ $cache_key ] = null;
        return $cache[ $cache_key ];
    }

    $cache[ $cache_key ] = [
        'price'        => (float) $najnizsza,
        'short_period' => $krotszy_okres,
        'fallback'     => $fallback,
    ];

    return $cache[ $cache_key ];
}

function mp_pobierz_aktualna_cene_produktu_do_omnibus( $product_id ) {
    $promocja = mp_aktywna_promocja( $product_id );

    if ( $promocja && isset( $promocja->sale_price ) ) {
        return (float) $promocja->sale_price;
    }

    if ( get_post_meta( $product_id, '_mp_aktywna', true ) ) {
        $cena_poprzednia = get_post_meta( $product_id, '_mp_poprzednia_price', true );

        if ( $cena_poprzednia !== '' ) {
            return (float) $cena_poprzednia;
        }
    }

    $cena = get_post_meta( $product_id, '_price', true );

    if ( $cena === '' ) {
        $cena = get_post_meta( $product_id, '_regular_price', true );
    }

    return $cena !== '' ? (float) $cena : 0;
}

function mp_pobierz_aktywna_reczna_obnizke_ceny( $product_id ) {
    global $wpdb;

    $product_id = absint( $product_id );

    if ( ! $product_id ) {
        return null;
    }

    $cena_aktualna = mp_pobierz_aktualna_cene_produktu_do_omnibus( $product_id );

    if ( $cena_aktualna <= 0 ) {
        return null;
    }

    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $od              = date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( 30 * DAY_IN_SECONDS ) );
    $ostatni_wpis    = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT id, price, recorded_at
             FROM {$tabela_historii}
             WHERE product_id = %d
             ORDER BY recorded_at DESC, id DESC
             LIMIT 1",
            $product_id
        )
    );

    if ( ! $ostatni_wpis || abs( (float) $ostatni_wpis->price - (float) $cena_aktualna ) >= 0.01 || $ostatni_wpis->recorded_at < $od ) {
        return null;
    }

    $poprzedni_wpis = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT id, price, recorded_at
             FROM {$tabela_historii}
             WHERE product_id = %d
               AND (
                    recorded_at < %s
                    OR (recorded_at = %s AND id < %d)
               )
               AND ABS(price - %f) >= 0.01
             ORDER BY recorded_at DESC, id DESC
             LIMIT 1",
            $product_id,
            $ostatni_wpis->recorded_at,
            $ostatni_wpis->recorded_at,
            (int) $ostatni_wpis->id,
            $cena_aktualna
        )
    );

    if ( ! $poprzedni_wpis || (float) $poprzedni_wpis->price <= ( $cena_aktualna + 0.01 ) ) {
        return null;
    }

    return (object) [
        'id'               => 0,
        'product_id'       => $product_id,
        'start_date'       => $ostatni_wpis->recorded_at,
        'base_price'       => (float) $poprzedni_wpis->price,
        'sale_price'       => $cena_aktualna,
        'status'           => 'manual_price_current',
        'start_history_id' => (int) $ostatni_wpis->id,
    ];
}

function mp_pobierz_najnizsze_aktywne_okno_obnizki( $product_id ) {
    global $wpdb;

    $product_id = absint( $product_id );

    if ( ! $product_id ) {
        return null;
    }

    static $cache = [];

    if ( array_key_exists( $product_id, $cache ) ) {
        return $cache[ $product_id ];
    }

    $cache[ $product_id ] = null;
    $teraz_ts             = current_time( 'timestamp' );
    $teraz                = current_time( 'mysql' );
    $od                   = date( 'Y-m-d H:i:s', $teraz_ts - ( 30 * DAY_IN_SECONDS ) );
    $kandydaci            = [];

    $tabela_promocji = $wpdb->prefix . MP_TABELA;
    $promocje = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT id, product_id, start_date, end_date, base_price, sale_price
             FROM {$tabela_promocji}
             WHERE product_id = %d
               AND status IN ('active', 'scheduled', 'expired')
               AND start_date <= %s
               AND end_date >= %s
               AND sale_price IS NOT NULL
               AND sale_price > 0
               AND (base_price IS NULL OR sale_price < base_price)
             ORDER BY start_date ASC, id ASC",
            $product_id,
            $teraz,
            $od
        )
    );

    foreach ( $promocje as $promocja ) {
        $kandydaci[] = [
            'price'      => (float) $promocja->sale_price,
            'start_date' => $promocja->start_date,
            'base_price' => (float) $promocja->base_price,
            'source'     => 'promo_price_window',
            'source_id'  => (int) $promocja->id,
        ];
    }

    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;
    $poprzedni_wpis = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT id, price, recorded_at
             FROM {$tabela_historii}
             WHERE product_id = %d
               AND recorded_at < %s
             ORDER BY recorded_at DESC, id DESC
             LIMIT 1",
            $product_id,
            $od
        )
    );

    $historia = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT id, price, recorded_at
             FROM {$tabela_historii}
             WHERE product_id = %d
               AND recorded_at >= %s
               AND recorded_at <= %s
             ORDER BY recorded_at ASC, id ASC",
            $product_id,
            $od,
            $teraz
        )
    );

    $poprzednia_cena = $poprzedni_wpis ? (float) $poprzedni_wpis->price : null;

    foreach ( $historia as $wpis ) {
        $cena = (float) $wpis->price;

        if ( $poprzednia_cena !== null && $cena < ( $poprzednia_cena - 0.01 ) ) {
            $kandydaci[] = [
                'price'            => $cena,
                'start_date'       => $wpis->recorded_at,
                'base_price'       => $poprzednia_cena,
                'source'           => 'manual_price_window',
                'source_id'        => (int) $wpis->id,
                'start_history_id' => (int) $wpis->id,
            ];
        }

        $poprzednia_cena = $cena;
    }

    $aktualna_cena = mp_pobierz_aktualna_cene_produktu_do_omnibus( $product_id );

    if ( $aktualna_cena > 0 ) {
        foreach ( $historia as $wpis ) {
            $cena = (float) $wpis->price;

            if ( $cena < ( $aktualna_cena - 0.01 ) ) {
                $kandydaci[] = [
                    'price'      => $cena,
                    'start_date' => $wpis->recorded_at,
                    'base_price' => $aktualna_cena,
                    'source'     => 'history_low_window',
                    'source_id'  => (int) $wpis->id,
                ];
            }
        }
    }

    if ( empty( $kandydaci ) ) {
        return null;
    }

    usort(
        $kandydaci,
        function ( $a, $b ) {
            if ( abs( $a['price'] - $b['price'] ) >= 0.01 ) {
                return $a['price'] < $b['price'] ? -1 : 1;
            }

            return strcmp( $b['start_date'], $a['start_date'] );
        }
    );

    $najlepszy      = $kandydaci[0];
    $status         = $najlepszy['source'] === 'promo_price_window' ? 'promo_price_window' : 'manual_price_window';

    $cache[ $product_id ] = (object) [
        'id'               => 0,
        'product_id'       => $product_id,
        'start_date'       => $najlepszy['start_date'],
        'base_price'       => isset( $najlepszy['base_price'] ) ? (float) $najlepszy['base_price'] : 0,
        'sale_price'       => $aktualna_cena,
        'status'           => $status,
        'omnibus_price'    => (float) $najlepszy['price'],
        'start_history_id' => isset( $najlepszy['start_history_id'] ) ? (int) $najlepszy['start_history_id'] : 0,
    ];

    return $cache[ $product_id ];
}

function mp_pobierz_obnizke_do_informacji_omnibus( $product_id ) {
    $promocja = mp_aktywna_promocja( $product_id );

    if ( $promocja ) {
        return $promocja;
    }

    $reczna_obnizka = mp_pobierz_aktywna_reczna_obnizke_ceny( $product_id );

    if ( $reczna_obnizka ) {
        return $reczna_obnizka;
    }

    $okno_obnizki = mp_pobierz_najnizsze_aktywne_okno_obnizki( $product_id );

    if ( $okno_obnizki ) {
        return $okno_obnizki;
    }

    return null;
}

function mp_pobierz_procent_obnizki_omnibus( $promocja ) {
    if ( ! $promocja || empty( $promocja->sale_price ) ) {
        return null;
    }

    $dane = mp_pobierz_najnizsza_cene_przed_obnizka( $promocja );

    if ( ! $dane || empty( $dane['price'] ) ) {
        return null;
    }

    $cena_odniesienia = (float) $dane['price'];
    $cena_aktualna    = (float) $promocja->sale_price;

    if ( $cena_odniesienia <= 0 || $cena_aktualna <= 0 || $cena_aktualna >= $cena_odniesienia ) {
        return null;
    }

    $procent = round( ( ( $cena_odniesienia - $cena_aktualna ) / $cena_odniesienia ) * 100 );

    return $procent > 0 ? (int) $procent : null;
}

function mp_pobierz_procent_obnizki_regularnej( $cena_regularna, $cena_aktualna ) {
    $cena_regularna = (float) $cena_regularna;
    $cena_aktualna  = (float) $cena_aktualna;

    if ( $cena_regularna <= 0 || $cena_aktualna <= 0 || $cena_aktualna >= $cena_regularna ) {
        return null;
    }

    $procent = round( ( ( $cena_regularna - $cena_aktualna ) / $cena_regularna ) * 100 );

    return $procent > 0 ? (int) $procent : null;
}

function mp_renderuj_cene_omnibus( $promocja, $dodatkowa_klasa = '' ) {
    if ( ! $promocja ) {
        return false;
    }

    $dane = mp_pobierz_najnizsza_cene_przed_obnizka( $promocja );

    if ( ! $dane ) {
        return false;
    }

    $etykieta = $dane['short_period']
        ? 'najniższa cena od rozpoczęcia sprzedaży do obniżki'
        : 'najniższa cena z 30 dni przed obniżką';
    $cena_aktualna       = isset( $promocja->sale_price ) ? (float) $promocja->sale_price : 0;
    $cena_regularna      = isset( $promocja->base_price ) ? (float) $promocja->base_price : (float) get_post_meta( $promocja->product_id, '_regular_price', true );
    $czy_okno_obnizki    = isset( $promocja->status ) && in_array( $promocja->status, [ 'promo_price_window', 'manual_price_window', 'manual_price_current' ], true );
    if ( $czy_okno_obnizki ) {
        $etykieta = 'najniższa cena z ostatnich 30 dni';
    }
    $regularna_inna_od_omnibus = abs( $cena_regularna - (float) $dane['price'] ) >= 0.01;
    $procent_regularny = mp_pobierz_procent_obnizki_regularnej( $cena_regularna, $cena_aktualna );
    $aktywna_promocja  = mp_aktywna_promocja( $promocja->product_id );
    $procent_banera    = $aktywna_promocja ? mp_pobierz_procent_obnizki_omnibus( $aktywna_promocja ) : null;
    $pokaz_regularna   = $regularna_inna_od_omnibus
        && $aktywna_promocja
        && $procent_regularny
        && ( $procent_banera === null || (int) $procent_regularny !== (int) $procent_banera );
    $klasy           = trim( 'mp-price-reference ' . $dodatkowa_klasa );
    ?>
    <div class="<?php echo esc_attr( $klasy ); ?>" aria-label="<?php echo esc_attr( wp_strip_all_tags( wc_price( $dane['price'] ) . ' - ' . $etykieta ) ); ?>">
        <div class="mp-price-reference-row">
            <span class="mp-price-reference-value">
                <span class="mp-price-reference-lowest"><?php echo wp_kses_post( wc_price( $dane['price'] ) ); ?></span>
            </span>
            <span class="mp-price-reference-label">- <?php echo esc_html( $etykieta ); ?></span>
        </div>
        <?php if ( $pokaz_regularna ) : ?>
            <div class="mp-price-reference-row">
                <span class="mp-price-reference-value">
                    <del><?php echo wp_kses_post( wc_price( $cena_regularna ) ); ?></del><?php echo $procent_regularny ? ' <span class="mp-price-reference-regular-discount">(-' . esc_html( $procent_regularny ) . '%)</span>' : ''; ?>
                </span>
                <span class="mp-price-reference-label">- cena regularna</span>
            </div>
        <?php endif; ?>
    </div>
    <?php

    return true;
}

add_action( 'woocommerce_single_product_summary', 'mp_wyswietl_cene_omnibus', 14 );

function mp_wyswietl_cene_omnibus() {
    global $post;

    if ( ! $post ) {
        return;
    }

    $promocja = mp_pobierz_obnizke_do_informacji_omnibus( $post->ID );

    if ( ! mp_renderuj_cene_omnibus( $promocja ) ) {
        return;
    }
    ?>
    <style>
    .mp-price-reference {
        display: grid;
        gap: 3px;
        max-width: 100%;
        margin: -7px 0 14px;
        color: rgba(237, 242, 247, 0.64);
        font-size: 12.5px;
        line-height: 1.4;
        text-shadow: 0 1px 10px rgba(0,0,0,0.22);
    }
    .mp-price-reference-row {
        display: flex;
        align-items: baseline;
        gap: 5px;
        min-width: 0;
    }
    .mp-price-reference-value {
        flex: 0 0 auto;
        color: rgba(237, 242, 247, 0.82);
        font-weight: 400;
        white-space: nowrap;
    }
    .mp-price-reference-value del,
    .mp-price-reference-lowest {
        color: rgba(237, 242, 247, 0.76);
        font-weight: 400;
        text-decoration-thickness: 1px;
        text-decoration-color: rgba(237, 242, 247, 0.68);
    }
    .mp-price-reference-label {
        min-width: 0;
        color: rgba(237, 242, 247, 0.58);
    }
    .mp-price-reference-regular-discount {
        color: rgba(143, 199, 255, 0.78);
        font-weight: 500;
    }
    @media (max-width: 520px) {
        .mp-price-reference-row {
            flex-wrap: wrap;
            row-gap: 0;
        }
    }
    </style>
    <?php
}

add_action( 'woocommerce_after_shop_loop_item_title', 'mp_wyswietl_cene_omnibus_w_petli', 11 );

function mp_wyswietl_cene_omnibus_w_petli() {
    global $product;

    if ( ! $product ) {
        return;
    }

    $promocja = mp_pobierz_obnizke_do_informacji_omnibus( $product->get_id() );

    if ( ! mp_renderuj_cene_omnibus( $promocja, 'mp-price-reference-loop' ) ) {
        return;
    }

    static $style_wyswietlony = false;

    if ( $style_wyswietlony ) {
        return;
    }

    $style_wyswietlony = true;
    ?>
    <style>
    .woocommerce ul.products li.product .mp-price-reference-loop,
    .wc-block-grid__product .mp-price-reference-loop {
        display: grid;
        gap: 2px;
        max-width: 100%;
        overflow: hidden;
        margin: 4px 0 10px;
        color: rgba(237, 242, 247, 0.66);
        font-size: clamp(9.4px, 2.65vw, 11px);
        line-height: 1.35;
        text-align: inherit;
        text-shadow: 0 1px 8px rgba(0,0,0,0.18);
    }
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-row,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-row {
        display: flex;
        align-items: baseline;
        justify-content: inherit;
        gap: 4px;
        min-width: 0;
        flex-wrap: nowrap;
        white-space: nowrap;
        width: max-content;
        max-width: none;
    }
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-row.mp-price-reference-row-scroll,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-row.mp-price-reference-row-scroll {
        animation: mpPriceReferencePan var(--mp-scroll-duration, 5s) ease-in-out infinite alternate;
        will-change: transform;
    }
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-value,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-value {
        flex: 0 0 auto;
        color: rgba(237, 242, 247, 0.82);
        font-weight: 400;
        white-space: nowrap;
    }
    .woocommerce ul.products li.product .mp-price-reference-loop del,
    .wc-block-grid__product .mp-price-reference-loop del,
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-lowest,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-lowest {
        color: rgba(237, 242, 247, 0.76);
        font-weight: 400;
        text-decoration-thickness: 1px;
        text-decoration-color: rgba(237, 242, 247, 0.68);
    }
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-label,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-label {
        color: rgba(237, 242, 247, 0.58);
        min-width: 0;
        white-space: nowrap;
    }
    .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-regular-discount,
    .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-regular-discount {
        color: rgba(143, 199, 255, 0.82);
        font-weight: 500;
    }
    @keyframes mpPriceReferencePan {
        from { transform: translateX(0); }
        to { transform: translateX(var(--mp-scroll-distance, -24px)); }
    }
    @media (prefers-reduced-motion: reduce) {
        .woocommerce ul.products li.product .mp-price-reference-loop .mp-price-reference-row.mp-price-reference-row-scroll,
        .wc-block-grid__product .mp-price-reference-loop .mp-price-reference-row.mp-price-reference-row-scroll {
            animation: none;
        }
    }
    @media (hover: hover) and (pointer: fine) {
        .woocommerce ul.products li.product .mp-price-reference-loop,
        .wc-block-grid__product .mp-price-reference-loop {
            max-height: 0;
            margin-top: 0;
            margin-bottom: 0;
            opacity: 0;
            overflow: hidden;
            transform: translateY(-4px);
            transition: opacity .18s ease, transform .18s ease, max-height .18s ease, margin .18s ease;
        }
        .woocommerce ul.products li.product:hover .mp-price-reference-loop,
        .woocommerce ul.products li.product:focus-within .mp-price-reference-loop,
        .wc-block-grid__product:hover .mp-price-reference-loop,
        .wc-block-grid__product:focus-within .mp-price-reference-loop {
            max-height: 70px;
            margin: 4px 0 10px;
            opacity: 1;
            transform: translateY(0);
        }
    }
    /* Kadence pokazuje listę od 576 px. Poniżej tej szerokości wraca do kafelków. */
    @media (min-width: 576px) {
        .woocommerce ul.products.products-list-view li.product .mp-price-reference-loop {
            max-height: none;
            margin: 4px 0 10px;
            opacity: 1;
            transform: none;
            transition: none;
        }
        .woocommerce ul.products.products-list-view li.product .mp-price-reference-loop .mp-price-reference-row {
            width: auto;
            animation: none;
            will-change: auto;
        }
        .woocommerce ul.products.products-list-view li.product .mp-price-reference-loop .mp-price-reference-label {
            white-space: normal;
        }
    }
    </style>
    <script>
    (function () {
        var resizeTimer = null;

        function ustawPrzewijanieCen() {
            var rows = document.querySelectorAll('.mp-price-reference-loop .mp-price-reference-row');
            var listaDostepna = window.matchMedia('(min-width: 576px)').matches;

            rows.forEach(function (row) {
                var container = row.closest('.mp-price-reference-loop');
                if ( ! container ) return;

                row.classList.remove('mp-price-reference-row-scroll');
                row.style.removeProperty('--mp-scroll-distance');
                row.style.removeProperty('--mp-scroll-duration');

                if ( listaDostepna && row.closest('ul.products.products-list-view') ) return;

                var overflow = row.scrollWidth - container.clientWidth;

                if ( overflow > 3 ) {
                    row.style.setProperty('--mp-scroll-distance', '-' + Math.ceil(overflow + 8) + 'px');
                    row.style.setProperty('--mp-scroll-duration', Math.min(11, Math.max(6, overflow / 7)) + 's');
                    row.classList.add('mp-price-reference-row-scroll');
                }
            });
        }

        function zaplanujPomiar() {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(ustawPrzewijanieCen, 120);
        }

        function uruchomPrzewijanieCen() {
            ustawPrzewijanieCen();
            // Przełączenie widoku nie zmienia szerokości okna przeglądarki.
            var obserwator = new MutationObserver(zaplanujPomiar);
            document.querySelectorAll('.woocommerce ul.products').forEach(function (lista) {
                obserwator.observe(lista, { attributeFilter: ['class'] });
            });
        }

        if ( document.readyState === 'loading' ) {
            document.addEventListener('DOMContentLoaded', uruchomPrzewijanieCen);
        } else {
            uruchomPrzewijanieCen();
        }

        window.addEventListener('load', ustawPrzewijanieCen);
        window.addEventListener('resize', zaplanujPomiar);
    })();
    </script>
    <?php
}

// Filtr woocommerce_sale_flash podmienia domyślną ikonkę "Promocja!" na nasze czerwone kółko z procentem.
// Wyświetla się na liście produktów i na stronie pojedynczego produktu.
add_filter( 'woocommerce_sale_flash', 'mp_ikona_promocji', 10, 3 );

function mp_ikona_promocji( $html, $post, $produkt ) {
    // Na stronie pojedynczego produktu chowamy kółko - info o zniżce jest już w banerze
    if ( is_product() ) return '';

    $promocja = mp_aktywna_promocja( $produkt->get_id() );
    if ( ! $promocja ) return $html; // jeśli brak promocji - zwracamy oryginalny HTML bez zmian

    static $mp_loop_assets_wyswietlone = false;
    static $mp_loop_counter = 0;

    $mp_loop_counter++;
    $znizka         = mp_pobierz_procent_obnizki_omnibus( $promocja );
    $strefa_czasowa = new DateTimeZone( wp_timezone_string() );
    $data_konca     = new DateTime( $promocja->end_date, $strefa_czasowa );
    $koniec_ms      = $data_konca->getTimestamp() * 1000;
    $id_licznika    = 'mp-loop-timer-' . $produkt->get_id() . '-' . $mp_loop_counter;

    // ob_start() i ob_get_clean() to buforowanie wyjścia - zamiast echo, zbieramy HTML do zmiennej
    ob_start();
    ?>
    <span class="mp-ikona" aria-label="<?php echo esc_attr( $znizka ? 'Promocja ' . $znizka . '%' : 'Oferta promocyjna' ); ?>">
        <span class="mp-ikona-inner"><?php echo $znizka ? '&minus;' . esc_html( $znizka ) . '%' : 'PROMO'; ?></span>
    </span>
    <span class="mp-loop-countdown" id="<?php echo esc_attr( $id_licznika ); ?>" data-mp-koniec="<?php echo esc_attr( $koniec_ms ); ?>" aria-label="Oferta ważna jeszcze">
        <span class="mp-loop-time-cell">
            <strong data-unit="h">00</strong>
            <small>godz.</small>
        </span>
        <span class="mp-loop-time-cell">
            <strong data-unit="m">00</strong>
            <small>min.</small>
        </span>
        <span class="mp-loop-time-cell">
            <strong data-unit="s">00</strong>
            <small>sek.</small>
        </span>
    </span>
    <?php if ( ! $mp_loop_assets_wyswietlone ) : ?>
    <style>
    /* ukrywamy domyślną ikonkę WooCommerce żeby nie wyświetlały się obie naraz */
    .woocommerce-loop-product__link .onsale,
    .woocommerce span.onsale { display: none !important; }
    .woocommerce ul.products li.product,
    .wc-block-grid__product {
        position: relative;
    }

    .mp-ikona {
        position: absolute;
        top: 10px;
        right: 10px;
        left: auto;
        z-index: 12;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 52px;
        height: 29px;
        padding: 0 12px;
        border-radius: 999px;
        color: #fff;
        background: linear-gradient(90deg, #3296ff 0%, #7c5cff 100%);
        border: 1px solid rgba(255,255,255,0.16);
        box-shadow:
            0 10px 22px rgba(50, 150, 255, 0.28),
            inset 0 1px 0 rgba(255,255,255,0.08);
        animation: mp-pop .28s ease-out;
    }
    @keyframes mp-pop {
        from { transform: translateY(-6px) scale(.94); opacity: 0; }
        to   { transform: translateY(0) scale(1); opacity: 1; }
    }
    .mp-ikona-inner {
        font-size: 14px;
        font-weight: 800;
        line-height: 1;
        letter-spacing: .01em;
    }
    .mp-loop-media-wrap {
        position: relative !important;
        display: block;
    }
    .mp-loop-countdown {
        position: absolute;
        left: 50%;
        bottom: 12px;
        z-index: 11;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        padding: 6px;
        border-radius: 12px;
        overflow: hidden;
        background:
            radial-gradient(85% 130% at 0% 0%, rgba(50, 150, 255, 0.26), transparent 58%),
            radial-gradient(75% 120% at 100% 100%, rgba(124, 92, 255, 0.24), transparent 60%),
            linear-gradient(135deg, rgba(10, 14, 28, 0.94) 0%, rgba(19, 25, 51, 0.94) 58%, rgba(10, 14, 28, 0.94) 100%);
        border: 1px solid rgba(120, 179, 255, 0.26);
        box-shadow:
            0 14px 30px rgba(4, 10, 24, 0.34),
            0 0 22px rgba(50, 150, 255, 0.16),
            inset 0 1px 0 rgba(255,255,255,0.08);
        backdrop-filter: blur(10px);
        transform: translateX(-50%);
        transition: transform .24s cubic-bezier(.22, 1, .36, 1), bottom .24s cubic-bezier(.22, 1, .36, 1), box-shadow .24s ease;
        will-change: transform;
    }
    @media (hover: hover) and (pointer: fine) {
        .woocommerce ul.products li.product:hover .mp-loop-countdown,
        .woocommerce ul.products li.product:focus-within .mp-loop-countdown,
        .wc-block-grid__product:hover .mp-loop-countdown,
        .wc-block-grid__product:focus-within .mp-loop-countdown {
            transform: translate(-50%, -30px);
            box-shadow:
                0 18px 34px rgba(4, 10, 24, 0.38),
                0 0 26px rgba(50, 150, 255, 0.2),
                inset 0 1px 0 rgba(255,255,255,0.08);
        }
    }
    @media (min-width: 576px) {
        .woocommerce ul.products.products-list-view li.product .mp-loop-countdown {
            transform: translateX(-50%);
            transition: none;
        }
    }
    .mp-loop-countdown::before {
        content: "";
        position: absolute;
        inset: 0;
        background-image:
            linear-gradient(rgba(255, 255, 255, 0.028) 1px, transparent 1px),
            linear-gradient(90deg, rgba(255, 255, 255, 0.028) 1px, transparent 1px);
        background-size: 18px 18px;
        pointer-events: none;
    }
    .mp-loop-time-cell {
        position: relative;
        z-index: 1;
        display: grid;
        place-items: center;
        min-width: 35px;
        padding: 5px 5px 4px;
        border-radius: 7px;
        color: #fff;
        background:
            linear-gradient(180deg, rgba(21, 25, 50, 0.96) 0%, rgba(8, 11, 27, 0.98) 100%);
        border: 1px solid rgba(124, 92, 255, 0.28);
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,0.08),
            0 7px 14px rgba(0,0,0,0.2);
        font-family: "JetBrains Mono", "SFMono-Regular", Consolas, monospace;
        line-height: 1;
    }
    .mp-loop-time-cell strong {
        color: #fff;
        font-size: 12px;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
        text-shadow: 0 0 14px rgba(50, 150, 255, 0.45);
    }
    .mp-loop-time-cell small {
        margin-top: 2px;
        color: rgba(255, 255, 255, 0.58);
        font-family: inherit;
        font-size: 7px;
        font-weight: 700;
        text-transform: uppercase;
    }
    .mp-loop-countdown.mp-loop-expired {
        display: none;
    }
    @media (max-width: 767px), (hover: none) and (pointer: coarse) {
        .mp-loop-timer-anchor {
            position: relative;
        }
        .mp-loop-countdown {
            bottom: 9px;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            width: min(180px, calc(100% - 16px));
            box-sizing: border-box;
            container-type: inline-size;
            gap: 5px;
            padding: 6px;
            border-radius: 12px;
        }
        .woocommerce ul.products li.product .mp-loop-countdown.mp-loop-countdown-attached,
        .wc-block-grid__product .mp-loop-countdown.mp-loop-countdown-attached {
            top: 0;
            bottom: auto;
            transform: translate(-50%, calc(-100% - 8px));
        }
        .mp-loop-time-cell {
            min-width: 0;
            padding: 6px 3px 5px;
            border-radius: 8px;
        }
        .mp-loop-time-cell strong {
            font-size: 16px;
            font-size: clamp(10px, 10cqi, 18px);
        }
        .mp-loop-time-cell small {
            margin-top: 3px;
            font-size: 8px;
            font-size: clamp(5px, 5cqi, 8px);
        }
    }
    </style>
    <script>
    (function () {
        var widokMobilny = window.matchMedia('(max-width: 767px), (hover: none) and (pointer: coarse)');
        var listaDostepna = window.matchMedia('(min-width: 576px)');

        function dopelnij(n) { return n < 10 ? '0' + n : String(n); }

        function ustawPozycje(timer) {
            var card = timer.closest('li.product, .wc-block-grid__product');
            if ( ! card ) return;

            var img = card.querySelector('img');
            if ( ! img || ! img.parentElement ) return;

            img.parentElement.classList.add('mp-loop-media-wrap');
            var details = card.querySelector('.product-details');
            var widokListy = listaDostepna.matches && card.closest('ul.products.products-list-view');
            var anchor = widokMobilny.matches && ! widokListy && details ? details : img.parentElement;

            // Na dotyku licznik dziedziczy ruch panelu motywu, bez osobnej animacji.
            timer.classList.toggle('mp-loop-countdown-attached', anchor === details);
            if ( anchor === details ) {
                details.classList.add('mp-loop-timer-anchor');
            } else if ( details ) {
                details.classList.remove('mp-loop-timer-anchor');
            }
            if ( timer.parentElement !== anchor ) {
                anchor.appendChild(timer);
            }
        }

        function zmienWidok() {
            document.querySelectorAll('.mp-loop-countdown[data-mp-ready="1"]').forEach(ustawPozycje);
        }

        [widokMobilny, listaDostepna].forEach(function (widok) {
            if ( widok.addEventListener ) {
                widok.addEventListener('change', zmienWidok);
            } else {
                widok.addListener(zmienWidok);
            }
        });

        function aktualizuj(timer) {
            var koniec = parseInt(timer.getAttribute('data-mp-koniec'), 10);
            var roznica = koniec - Date.now();

            if ( ! koniec || roznica <= 0 ) {
                timer.classList.add('mp-loop-expired');
                return;
            }

            var h = Math.floor( roznica / 3600000 );
            var m = Math.floor( ( roznica % 3600000 ) / 60000 );
            var s = Math.floor( ( roznica % 60000 ) / 1000 );

            timer.querySelector('[data-unit="h"]').textContent = dopelnij(h);
            timer.querySelector('[data-unit="m"]').textContent = dopelnij(m);
            timer.querySelector('[data-unit="s"]').textContent = dopelnij(s);
        }

        function start() {
            var timery = document.querySelectorAll('.mp-loop-countdown:not([data-mp-ready="1"])');
            var obserwator = new MutationObserver(zmienWidok);
            timery.forEach(function (timer) {
                var lista = timer.closest('ul.products');
                if ( lista ) obserwator.observe(lista, { attributeFilter: ['class'] });
                timer.setAttribute('data-mp-ready', '1');
                ustawPozycje(timer);
                aktualizuj(timer);
                setInterval(function () { aktualizuj(timer); }, 1000);
            });
        }

        if ( document.readyState === 'loading' ) {
            document.addEventListener('DOMContentLoaded', start);
        } else {
            start();
        }
    })();
    </script>
    <?php $mp_loop_assets_wyswietlone = true; ?>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}

// Hook woocommerce_single_product_summary odpala się wewnątrz strony produktu.
// Priorytet 15 oznacza że baner pojawi się po tytule i cenie (domyślny priorytet to 10).
add_action( 'woocommerce_single_product_summary', 'mp_wyswietl_licznik', 15 );

function mp_wyswietl_licznik() {
    global $post;
    $promocja = mp_aktywna_promocja( $post->ID );
    if ( ! $promocja ) return;

    // Tworzymy obiekt DateTime ze strefą czasową WordPressa.
    // Bez tego getTimestamp() zwróciłby czas UTC, a JavaScript liczyłby odliczanie od złego momentu.
    $strefa_czasowa = new DateTimeZone( wp_timezone_string() );
    $data_konca     = new DateTime( $promocja->end_date, $strefa_czasowa );
    $koniec_ms      = $data_konca->getTimestamp() * 1000; // *1000 bo JavaScript używa milisekund
    $znizka         = mp_pobierz_procent_obnizki_omnibus( $promocja );
    $id_banera      = 'mp-baner-' . $post->ID; // unikalne ID na wypadek gdyby na stronie było kilka produktów
    $liczba_oglada  = mp_liczba_ogladajacych_promocje( $post->ID, $promocja->id );
    $liczba_kupilo  = mp_liczba_kupionych_w_promocji( $promocja );
    $tekst_banera   = $znizka ? '&minus;' . esc_html( $znizka ) . '%' : 'OFERTA SPECJALNA';
    ?>

    <div class="mp-baner" id="<?php echo esc_attr( $id_banera ); ?>" data-product-id="<?php echo esc_attr( $post->ID ); ?>" data-promo-id="<?php echo esc_attr( $promocja->id ); ?>">
        <div class="mp-baner-bg" aria-hidden="true"></div>
        <div class="mp-baner-grid" aria-hidden="true"></div>

        <div class="mp-baner-content">
            <div class="mp-baner-left">
                <div class="mp-badge">
                    <span class="mp-badge-bolt" aria-hidden="true">&#9889;</span>
                    <span>PROMOCJA</span>
                </div>

                <div class="mp-offer-line">
                    <div class="mp-procent<?php echo $znizka ? '' : ' mp-procent-special'; ?>"><?php echo wp_kses_post( $tekst_banera ); ?></div>
                    <div class="mp-offer-text">Oferta ważna przez ograniczony czas</div>
                </div>
            </div>

            <div class="mp-baner-right">
                <div class="mp-timer-label">Kończy się za</div>
                <div class="mp-timer">
                    <div class="mp-time-group">
                        <span class="mp-val" data-unit="h" aria-label="Godziny">00</span>
                        <div class="mp-time-label">GODZ.</div>
                    </div>
                    <span class="mp-separator" aria-hidden="true">:</span>
                    <div class="mp-time-group">
                        <span class="mp-val" data-unit="m" aria-label="Minuty">00</span>
                        <div class="mp-time-label">MIN.</div>
                    </div>
                    <span class="mp-separator" aria-hidden="true">:</span>
                    <div class="mp-time-group">
                        <span class="mp-val" data-unit="s" aria-label="Sekundy">00</span>
                        <div class="mp-time-label">SEK.</div>
                    </div>
                </div>
            </div>

            <div class="mp-social" data-mp-social>
                <span class="mp-social-chip mp-social-chip-viewers" data-mp-viewers-wrap<?php echo $liczba_oglada > 0 ? '' : ' style="display:none;"'; ?>>
                    <span class="mp-live-dot" aria-hidden="true"></span>
                    <strong data-mp-viewers><?php echo esc_html( $liczba_oglada ); ?></strong> osób ogląda teraz
                </span>
                <span class="mp-social-chip mp-social-chip-sold" data-mp-sold-wrap<?php echo $liczba_kupilo > 0 ? '' : ' style="display:none;"'; ?>>
                    <span class="mp-cart-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" focusable="false">
                            <path d="M7 18.5a1.4 1.4 0 1 0 0 2.8 1.4 1.4 0 0 0 0-2.8Zm9.4 0a1.4 1.4 0 1 0 0 2.8 1.4 1.4 0 0 0 0-2.8ZM4.2 3.2H2.5a.9.9 0 0 0 0 1.8h1.1l2.5 10.6a1.9 1.9 0 0 0 1.9 1.5h8.8a1.9 1.9 0 0 0 1.8-1.3l2.1-6.2A1.4 1.4 0 0 0 19.4 7H6.2l-.4-1.9a2 2 0 0 0-1.6-1.9Zm2.4 5.6h12.1l-1.8 5.5a.4.4 0 0 1-.4.3H8.1a.4.4 0 0 1-.4-.3L6.6 8.8Z"/>
                        </svg>
                    </span>
                    <strong data-mp-sold><?php echo esc_html( $liczba_kupilo ); ?></strong> egz. kupiono w promocji
                </span>
                <span class="mp-social-pending" data-mp-pending<?php echo ( $liczba_oglada > 0 || $liczba_kupilo > 0 ) ? ' style="display:none;"' : ''; ?>>Sprawdzamy aktywność...</span>
            </div>
        </div>
    </div>

    <style>
    .mp-baner,
    .mp-baner * {
        box-sizing: border-box;
    }
    .mp-baner {
        --mp-blue: #3296ff;
        --mp-violet: #7c5cff;
        --mp-ink: #0a0e1c;
        --mp-ink-2: #131933;
        --mp-text-soft: rgba(255, 255, 255, 0.75);
        --mp-text-muted: rgba(255, 255, 255, 0.55);
        display: block;
        position: relative;
        overflow: hidden;
        width: 100%;
        max-width: 620px;
        min-height: 130px;
        margin: 18px 0 22px;
        border-radius: 14px;
        color: #fff;
        background: var(--mp-ink);
        font-family: inherit;
    }
    .mp-baner-bg,
    .mp-baner-grid {
        position: absolute;
        inset: 0;
        pointer-events: none;
    }
    .mp-baner-bg {
        background:
            radial-gradient(60% 100% at 0% 0%, rgba(50, 150, 255, 0.35), rgba(0, 0, 0, 0) 60%),
            radial-gradient(50% 100% at 100% 100%, rgba(124, 92, 255, 0.32), rgba(0, 0, 0, 0) 55%),
            linear-gradient(135deg, var(--mp-ink) 0%, var(--mp-ink-2) 50%, var(--mp-ink) 100%);
    }
    .mp-baner-grid {
        background-image:
            linear-gradient(rgba(255, 255, 255, 0.024) 1px, transparent 1px),
            linear-gradient(90deg, rgba(255, 255, 255, 0.024) 1px, transparent 1px);
        background-size: 49px 49px;
    }
    .mp-baner-content {
        position: relative;
        z-index: 1;
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        column-gap: 18px;
        row-gap: 10px;
        align-items: center;
        min-height: 94px;
        padding: 17px 22px 16px;
    }
    .mp-baner-left {
        min-width: 0;
    }
    .mp-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 9px;
        border-radius: 999px;
        color: #fff;
        background-image: linear-gradient(90deg, var(--mp-blue), var(--mp-violet));
        box-shadow: 0 0 18px rgba(50, 150, 255, 0.5);
        font-size: 10px;
        font-weight: 800;
        line-height: 13px;
        text-transform: uppercase;
        letter-spacing: 1.4px;
    }
    .mp-badge-bolt {
        font-size: 13px;
        line-height: 1;
    }
    .mp-offer-line {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 12px;
        row-gap: 2px;
        margin: 8px 0 10px;
        min-width: 0;
    }
    .mp-procent {
        display: block;
        flex: 0 0 auto;
        font-size: 38px;
        font-weight: 900;
        line-height: 38px;
        letter-spacing: 0;
        color: #fff;
        background-image: linear-gradient(#fff 30%, var(--mp-blue) 100%);
        -webkit-background-clip: text;
        background-clip: text;
        -webkit-text-fill-color: transparent;
    }
    .mp-procent-special {
        max-width: 260px;
        font-size: 28px;
        line-height: 30px;
        letter-spacing: .02em;
        text-transform: uppercase;
    }
    .mp-offer-text {
        font-size: 15px;
        line-height: 17px;
        color: var(--mp-text-soft);
        white-space: normal;
    }
    .mp-social {
        grid-column: 1 / -1;
        display: grid;
        grid-template-columns: max-content max-content;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: 22px;
        color: rgba(255,255,255,0.7);
        font-size: 11px;
        line-height: 1.2;
        min-width: 0;
    }
    .mp-social-chip {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        max-width: 100%;
        min-height: 24px;
        padding: 4px 10px 4px 7px;
        border-radius: 999px;
        color: rgba(255,255,255,0.78);
        background:
            linear-gradient(90deg, rgba(50, 150, 255, 0.1), rgba(124, 92, 255, 0.11)),
            rgba(8, 12, 28, 0.36);
        border: 1px solid rgba(124, 92, 255, 0.15);
        box-shadow:
            0 8px 18px rgba(0,0,0,0.12),
            inset 0 1px 0 rgba(255,255,255,0.05);
        white-space: nowrap;
    }
    .mp-social strong {
        color: #fff;
        font-weight: 800;
    }
    .mp-live-dot,
    .mp-cart-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: 0 0 auto;
        width: 17px;
        height: 17px;
        border-radius: 50%;
    }
    .mp-live-dot {
        background: rgba(34, 197, 94, 0.14);
        box-shadow: 0 0 14px rgba(34, 197, 94, 0.18);
    }
    .mp-live-dot::before {
        content: "";
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #22c55e;
        box-shadow: 0 0 9px rgba(34, 197, 94, 0.5);
    }
    .mp-cart-icon {
        color: #8fc7ff;
        background: rgba(50, 150, 255, 0.14);
        box-shadow: 0 0 14px rgba(50, 150, 255, 0.18);
    }
    .mp-cart-icon svg {
        width: 12px;
        height: 12px;
        fill: currentColor;
    }
    .mp-social-pending {
        display: inline-flex;
        align-items: center;
        grid-column: 1 / -1;
        min-height: 22px;
        padding: 4px 8px;
        border-radius: 999px;
        color: rgba(255,255,255,0.5);
        background: rgba(8, 12, 28, 0.26);
        border: 1px solid rgba(255,255,255,0.05);
    }
    .mp-baner-right {
        min-width: 0;
        padding-left: 16px;
        border-left: 1px solid rgba(255, 255, 255, 0.08);
    }
    .mp-timer-label {
        margin-bottom: 6px;
        color: var(--mp-text-muted);
        font-size: 10px;
        font-weight: 600;
        letter-spacing: 1.8px;
    }
    .mp-timer {
        display: flex;
        align-items: flex-start;
        gap: 6px;
        white-space: nowrap;
    }
    .mp-time-group {
        display: grid;
        justify-items: center;
        gap: 7px;
    }
    .mp-val {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 48px;
        height: 40px;
        padding: 0 7px;
        border-radius: 7px;
        color: #fff;
        background:
            linear-gradient(180deg, rgba(22, 16, 40, 0.98) 0%, rgba(10, 6, 24, 0.98) 100%);
        border: 1px solid rgba(120, 80, 255, 0.2);
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,0.08),
            0 8px 18px rgba(0,0,0,0.18);
        font-family: "JetBrains Mono", "SFMono-Regular", Consolas, monospace;
        font-size: 26px;
        font-weight: 700;
        line-height: 1;
        font-variant-numeric: tabular-nums;
    }
    .mp-time-label {
        color: var(--mp-text-muted);
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 1.5px;
    }
    .mp-separator {
        margin-top: 7px;
        color: rgba(255,255,255,0.35);
        font-size: 24px;
        font-weight: 800;
        line-height: 26px;
    }

    @media (max-width: 640px) {
        .mp-baner {
            min-height: 118px;
            max-width: 100%;
            border-radius: 12px;
        }
        .mp-baner-content {
            grid-template-columns: minmax(0, 1fr) auto;
            column-gap: 10px;
            row-gap: 9px;
            min-height: 0;
            padding: 14px 14px 13px;
            text-align: left;
        }
        .mp-baner-left {
            display: block;
            min-width: 0;
        }
        .mp-badge {
            padding: 3px 8px;
            font-size: 9px;
            line-height: 12px;
            letter-spacing: 1.25px;
        }
        .mp-badge-bolt {
            font-size: 12px;
        }
        .mp-offer-line {
            display: grid;
            gap: 2px;
            margin: 8px 0 0;
            justify-content: start;
            text-align: left;
        }
        .mp-procent {
            font-size: clamp(29px, 9vw, 36px);
            line-height: .95;
        }
        .mp-procent-special {
            max-width: 160px;
            font-size: clamp(20px, 6.4vw, 25px);
            line-height: 1.05;
        }
        .mp-offer-text {
            max-width: 180px;
            font-size: 13px;
            line-height: 1.2;
        }
        .mp-baner-right {
            display: block;
            align-self: center;
            padding-left: 10px;
            border-left: 1px solid rgba(255, 255, 255, 0.08);
        }
        .mp-timer-label {
            margin-bottom: 5px;
            font-size: 9px;
            letter-spacing: 1.35px;
        }
        .mp-timer {
            justify-content: flex-start;
            gap: 4px;
            flex-wrap: nowrap;
        }
        .mp-time-group {
            gap: 5px;
        }
        .mp-val {
            min-width: 36px;
            height: 34px;
            padding: 0 5px;
            border-radius: 6px;
            font-size: 22px;
        }
        .mp-time-label {
            font-size: 8px;
            letter-spacing: 1.15px;
        }
        .mp-separator {
            margin-top: 6px;
            font-size: 20px;
            line-height: 22px;
        }
        .mp-social {
            grid-template-columns: repeat(2, minmax(0, max-content));
            justify-content: center;
            gap: 6px;
            font-size: 10px;
        }
        .mp-social-chip {
            justify-content: center;
            min-width: 0;
            min-height: 22px;
            padding: 4px 8px 4px 6px;
            gap: 6px;
        }
        .mp-live-dot,
        .mp-cart-icon {
            width: 15px;
            height: 15px;
        }
        .mp-live-dot::before {
            width: 6px;
            height: 6px;
        }
        .mp-cart-icon svg {
            width: 11px;
            height: 11px;
        }
    }

    @media (max-width: 420px) {
        .mp-baner-content {
            column-gap: 8px;
            padding: 13px 12px 12px;
        }
        .mp-procent {
            font-size: clamp(27px, 8.4vw, 32px);
        }
        .mp-procent-special {
            max-width: 142px;
            font-size: clamp(18px, 5.7vw, 22px);
        }
        .mp-social {
            grid-template-columns: 1fr;
            font-size: 10px;
        }
        .mp-val {
            min-width: 34px;
            height: 32px;
            font-size: 20px;
        }
        .mp-offer-text {
            max-width: 155px;
            font-size: 12.5px;
        }
    }

    @media (max-width: 360px) {
        .mp-baner-content {
            grid-template-columns: 1fr;
            text-align: center;
        }
        .mp-baner-left {
            display: grid;
            justify-items: center;
        }
        .mp-offer-line {
            justify-content: center;
            text-align: center;
        }
        .mp-baner-right {
            justify-self: center;
            padding-left: 0;
            border-left: 0;
        }
        .mp-social {
            grid-template-columns: 1fr;
        }
    }
    </style>

    <script>
    // Owijamy kod w IIFE (Immediately Invoked Function Expression) - (function(){...})()
    // żeby zmienne nie wyciekały do globalnego scope'u przeglądarki
    (function () {
        var koniec   = <?php echo (int) $koniec_ms; ?>; // timestamp końca promocji w ms, wstrzyknięty przez PHP
        var bannerId = <?php echo wp_json_encode( $id_banera ); ?>;
        var baner    = document.getElementById( bannerId );
        if ( ! baner ) return;

        var ajaxUrl   = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
        var nonce     = <?php echo wp_json_encode( wp_create_nonce( 'mp_promo_stats' ) ); ?>;
        var productId = baner.getAttribute('data-product-id');
        var promoId   = baner.getAttribute('data-promo-id');
        var godz = baner.querySelector('[data-unit="h"]');
        var min  = baner.querySelector('[data-unit="m"]');
        var sek  = baner.querySelector('[data-unit="s"]');
        var social = baner.querySelector('[data-mp-social]');
        var viewersWrap = baner.querySelector('[data-mp-viewers-wrap]');
        var viewersEl = baner.querySelector('[data-mp-viewers]');
        var soldWrap = baner.querySelector('[data-mp-sold-wrap]');
        var soldEl = baner.querySelector('[data-mp-sold]');
        var pending = baner.querySelector('[data-mp-pending]');

        // Dopełnia liczbę zerem z lewej jeśli jest jednocyfrowa (np. 5 → "05")
        function dopelnij(n) { return n < 10 ? '0' + n : String(n); }

        function odliczaj() {
            var roznica = koniec - Date.now(); // Date.now() zwraca aktualny czas w ms
            if ( roznica <= 0 ) {
                baner.style.display = 'none'; // chowamy baner gdy promocja się skończyła
                return;
            }
            // Przeliczamy milisekundy na godziny, minuty i sekundy za pomocą dzielenia i reszty z dzielenia
            var h = Math.floor( roznica / 3600000 );
            var m = Math.floor( ( roznica % 3600000 ) / 60000 );
            var s = Math.floor( ( roznica % 60000 ) / 1000 );
            godz.textContent = dopelnij(h);
            min.textContent  = dopelnij(m);
            sek.textContent  = dopelnij(s);
            setTimeout( odliczaj, 1000 ); // wywołujemy siebie co sekundę (rekurencja przez setTimeout)
        }
        odliczaj();

        function ustawWidocznosc(el, widoczny) {
            if ( ! el ) return;
            el.style.display = widoczny ? '' : 'none';
        }

        function ustawStatystyki(dane) {
            if ( ! dane || ! dane.active ) {
                baner.style.display = 'none';
                return;
            }

            var viewers = parseInt(dane.viewers, 10) || 0;
            var sold    = parseInt(dane.sold, 10) || 0;

            if ( viewersEl ) viewersEl.textContent = String(viewers);
            if ( soldEl ) soldEl.textContent = String(sold);

            ustawWidocznosc(viewersWrap, viewers > 0);
            ustawWidocznosc(soldWrap, sold > 0);
            ustawWidocznosc(pending, viewers <= 0 && sold <= 0);

            if ( social ) {
                social.setAttribute('aria-live', 'polite');
            }
        }

        function aktualizujStatystyki() {
            if ( ! ajaxUrl || ! productId || ! promoId || ! window.fetch ) return;

            var body = new URLSearchParams();
            body.append('action', 'mp_promo_stats');
            body.append('nonce', nonce);
            body.append('product_id', productId);
            body.append('promo_id', promoId);

            fetch(ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            })
            .then(function (response) { return response.json(); })
            .then(function (response) {
                if ( response && response.success ) {
                    ustawStatystyki(response.data);
                }
            })
            .catch(function () {});
        }

        aktualizujStatystyki();
        setInterval(aktualizujStatystyki, 12000);
    })();
    </script>
    <?php
}
