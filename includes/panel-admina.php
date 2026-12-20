<?php
// Zabezpieczenie - blokuje bezpośredni dostęp do pliku przez URL
if ( ! defined( 'ABSPATH' ) ) exit;

// Rejestruje stronę w menu WordPressa po lewej stronie panelu admina
add_action( 'admin_menu', 'mp_menu_admina' );
function mp_menu_admina() {
    add_menu_page(
        'Menedżer Promocji', // tytuł strony w przeglądarce
        'Menedżer Promocji', // etykieta w menu
        'manage_woocommerce', // uprawnienie wymagane do zobaczenia tej strony
        'menedzer-promocji',       // unikalny slug strony (używany w URL)
        'mp_strona_admina',     // funkcja która renderuje zawartość strony
        'dashicons-tag',      // ikona z biblioteki dashicons WordPressa
        56                    // pozycja w menu (im wyższa liczba, tym niżej)
    );
}

function mp_admin_format_datetime_local( $mysql_date ) {
    return $mysql_date ? date( 'Y-m-d\TH:i', strtotime( $mysql_date ) ) : '';
}

function mp_admin_status_z_dat( $start, $koniec, $teraz ) {
    if ( strtotime( $koniec ) <= strtotime( $teraz ) ) {
        return 'expired';
    }

    return strtotime( $start ) <= strtotime( $teraz ) ? 'active' : 'scheduled';
}

function mp_admin_czy_cena_zmieniona( $stara_cena, $nowa_cena ) {
    return abs( (float) $stara_cena - (float) $nowa_cena ) >= 0.01;
}

function mp_admin_parse_cena( $cena ) {
    $cena = str_replace( ',', '.', (string) $cena );

    if ( function_exists( 'wc_format_decimal' ) ) {
        return (float) wc_format_decimal( $cena, 2 );
    }

    return round( (float) $cena, 2 );
}

function mp_admin_oblicz_procent_znizki( $cena_bazowa, $cena_promo ) {
    $cena_bazowa = (float) $cena_bazowa;
    $cena_promo  = (float) $cena_promo;

    if ( $cena_bazowa <= 0 || $cena_promo <= 0 || $cena_promo >= $cena_bazowa ) {
        return 0;
    }

    return round( ( ( $cena_bazowa - $cena_promo ) / $cena_bazowa ) * 100, 2 );
}

function mp_admin_pobierz_cene_omnibus( $produkt_id, $start, $cena_bazowa ) {
    if ( ! function_exists( 'mp_pobierz_najnizsza_cene_przed_obnizka' ) ) {
        return null;
    }

    $dane = mp_pobierz_najnizsza_cene_przed_obnizka(
        (object) [
            'id'         => 0,
            'product_id' => $produkt_id,
            'start_date' => $start,
            'base_price' => $cena_bazowa,
        ]
    );

    return $dane && isset( $dane['price'] ) ? (float) $dane['price'] : null;
}

function mp_admin_sprawdz_cene_promocyjna_omnibus( $produkt_id, $start, $cena_bazowa, $cena_promo, &$ostrzezenia ) {
    $cena_omnibus = mp_admin_pobierz_cene_omnibus( $produkt_id, $start, $cena_bazowa );

    if ( $cena_omnibus !== null && (float) $cena_promo >= (float) $cena_omnibus ) {
        $ostrzezenia[] = 'Uwaga: ustawiana cena promocyjna nie jest niższa od najniższej ceny z 30 dni przed obniżką. Promocja zostanie zapisana, ale na stronie klient zobaczy uczciwą informację Omnibus z ceną odniesienia.';
    }
}

function mp_admin_wyswietl_ostrzezenia( $ostrzezenia ) {
    if ( empty( $ostrzezenia ) ) {
        return;
    }

    foreach ( $ostrzezenia as $ostrzezenie ) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $ostrzezenie ) . '</p></div>';
    }
}

function mp_admin_resetuj_dane_testowe() {
    global $wpdb;

    $tabela_promocji = $wpdb->prefix . MP_TABELA;
    $tabela_historii = $wpdb->prefix . MP_TABELA_HISTORIA_CEN;

    $aktywne_promocje = $wpdb->get_results( "SELECT * FROM {$tabela_promocji} WHERE status = 'active'" );

    foreach ( $aktywne_promocje as $promocja ) {
        mp_przywroc_cene( $promocja->product_id );
    }

    $usuniete_promocje = (int) $wpdb->query( "DELETE FROM {$tabela_promocji}" );
    $usunieta_historia = (int) $wpdb->query( "DELETE FROM {$tabela_historii}" );

    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE '_transient_mp_sold_promo_%'
            OR option_name LIKE '_transient_timeout_mp_sold_promo_%'
            OR option_name LIKE '_transient_mp_viewers_%'
            OR option_name LIKE '_transient_timeout_mp_viewers_%'"
    );

    if ( function_exists( 'mp_zasiej_historie_cen' ) ) {
        mp_zasiej_historie_cen();
    }

    if ( function_exists( 'mp_wyczysc_cache_po_zmianie_promocji' ) ) {
        mp_wyczysc_cache_po_zmianie_promocji( 0, 'admin_reset_test_data' );
    }

    return [
        'promocje' => $usuniete_promocje,
        'historia' => $usunieta_historia,
    ];
}

function mp_strona_admina() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html__( 'Nie masz uprawnień do zarządzania promocjami.', 'sale-manager' ) );
    }

    global $wpdb;
    $tabela = $wpdb->prefix . MP_TABELA;

    if ( isset( $_POST['mp_akcja'] ) ) {
        $akcja = sanitize_key( wp_unslash( $_POST['mp_akcja'] ) );

        // check_admin_referer sprawdza nonce - zabezpieczenie przed atakami CSRF
        // Nonce to jednorazowy token generowany przez wp_nonce_field() w formularzu
        check_admin_referer( 'mp_nonce' );

        if ( $akcja === 'add' ) {
            $produkt_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;
            $cena_promo = isset( $_POST['sale_price'] ) ? mp_admin_parse_cena( wp_unslash( $_POST['sale_price'] ) ) : 0;
            // datetime-local zwraca format "2026-05-19T18:00" - zamieniamy T na spację i dodajemy sekundy
            $start      = isset( $_POST['start_date'] ) ? sanitize_text_field( str_replace( 'T', ' ', wp_unslash( $_POST['start_date'] ) ) . ':00' ) : '';
            $koniec     = isset( $_POST['end_date'] ) ? sanitize_text_field( str_replace( 'T', ' ', wp_unslash( $_POST['end_date'] ) ) . ':00' ) : '';

            $produkt     = function_exists('wc_get_product') ? wc_get_product( $produkt_id ) : null;
            $bledy       = [];
            $ostrzezenia = [];
            $teraz       = current_time( 'mysql' );

            if ( strtotime($start) <= strtotime($teraz) ) {
                $start = $teraz;
            }

            if ( ! $produkt ) $bledy[] = 'Nie znaleziono produktu.';
            if ( strtotime($koniec) <= strtotime($start) ) $bledy[] = 'Data końca musi być późniejsza niż data startu.';

            if ( empty($bledy) ) {
                $cena_bazowa = floatval( $produkt->get_regular_price() );
                if ( $cena_bazowa <= 0 ) {
                    $bledy[] = 'Produkt nie ma ustawionej ceny regularnej.';
                }

                if ( $cena_promo <= 0 ) {
                    $bledy[] = 'Cena promocyjna musi być większa od zera.';
                } elseif ( $cena_promo >= $cena_bazowa ) {
                    $bledy[] = 'Cena promocyjna musi być niższa niż obecna cena regularna produktu.';
                }
            }

            if ( empty($bledy) ) {
                // Sprawdzamy nakładanie się dat - dwie promocje kolidują jeśli:
                // nowa zaczyna się PRZED końcem starej I kończy się PO początku starej
                $kolizja = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT id FROM {$tabela}
                         WHERE product_id = %d
                           AND status IN ('active', 'scheduled')
                           AND start_date < %s
                           AND end_date   > %s
                         LIMIT 1",
                        $produkt_id, $koniec, $start
                    )
                );
                if ( $kolizja ) {
                    $bledy[] = 'Daty tej promocji nakładają się z inną już zaplanowaną promocją dla tego produktu.';
                }
            }

            if ( empty($bledy) ) {
                $znizka = mp_admin_oblicz_procent_znizki( $cena_bazowa, $cena_promo );
                $cena_odniesienia = get_post_meta( $produkt_id, '_price', true );
                $cena_odniesienia = $cena_odniesienia !== '' ? $cena_odniesienia : $cena_bazowa;
                $status     = 'scheduled';

                mp_admin_sprawdz_cene_promocyjna_omnibus( $produkt_id, $start, $cena_bazowa, $cena_promo, $ostrzezenia );

                if ( empty( $bledy ) ) {

                    // Jeśli data startu już minęła - aktywujemy promocję od razu zamiast czekać na cron
                    if ( strtotime($start) <= strtotime($teraz) && strtotime($koniec) > strtotime($teraz) ) {
                        $status = 'active';
                    }

                    $wynik = $wpdb->insert( $tabela, [
                        'product_id'       => $produkt_id,
                        'discount_percent' => $znizka,
                        'start_date'       => $start,
                        'end_date'         => $koniec,
                        'base_price'       => $cena_bazowa,
                        'sale_price'       => $cena_promo,
                        'status'           => $status,
                    ] );

                    if ( $wynik === false ) {
                        $bledy[] = 'Nie udało się zapisać promocji. Spróbuj ponownie.';
                    } else {
                        $promo_id = (int) $wpdb->insert_id;

                        if ( $status === 'active' ) {
                            if ( function_exists( 'mp_zapisz_historie_ceny' ) ) {
                                mp_zapisz_historie_ceny( $produkt_id, $cena_odniesienia, 'promo_reference', $promo_id, date( 'Y-m-d H:i:s', strtotime( $start ) - 1 ) );
                            }

                            mp_ustaw_cene_promo( $produkt_id, $cena_promo, $promo_id );
                        }

                        echo '<div class="notice notice-success is-dismissible"><p>Promocja dodana pomyślnie!</p></div>';
                    }
                }
            }

            mp_admin_wyswietl_ostrzezenia( $ostrzezenia );

            if ( ! empty($bledy) ) {
                foreach ( $bledy as $blad ) {
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($blad) . '</p></div>';
                }
            }
        }

        if ( $akcja === 'edit' ) {
            $id         = isset( $_POST['promo_id'] ) ? intval( $_POST['promo_id'] ) : 0;
            $produkt_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;
            $cena_promo = isset( $_POST['sale_price'] ) ? mp_admin_parse_cena( wp_unslash( $_POST['sale_price'] ) ) : 0;
            $start      = isset( $_POST['start_date'] ) ? sanitize_text_field( str_replace( 'T', ' ', wp_unslash( $_POST['start_date'] ) ) . ':00' ) : '';
            $koniec     = isset( $_POST['end_date'] ) ? sanitize_text_field( str_replace( 'T', ' ', wp_unslash( $_POST['end_date'] ) ) . ':00' ) : '';

            $stara_promocja = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tabela} WHERE id = %d", $id ) );
            $produkt        = function_exists('wc_get_product') ? wc_get_product( $produkt_id ) : null;
            $bledy          = [];
            $ostrzezenia    = [];
            $teraz          = current_time( 'mysql' );

            if ( ! $stara_promocja ) $bledy[] = 'Nie znaleziono promocji do edycji.';
            if ( $stara_promocja && $stara_promocja->status === 'expired' ) $bledy[] = 'Wygasłych promocji nie można edytować.';
            if ( ! $produkt ) $bledy[] = 'Nie znaleziono produktu.';
            if ( strtotime($koniec) <= strtotime($start) ) $bledy[] = 'Data końca musi być późniejsza niż data startu.';
            if ( strtotime($koniec) <= strtotime($teraz) ) $bledy[] = 'Data końca edytowanej promocji musi być w przyszłości.';

            if ( empty($bledy) ) {
                $cena_bazowa = floatval( $produkt->get_regular_price() );
                if ( $cena_bazowa <= 0 ) {
                    $bledy[] = 'Produkt nie ma ustawionej ceny regularnej.';
                }

                if ( $cena_promo <= 0 ) {
                    $bledy[] = 'Cena promocyjna musi być większa od zera.';
                } elseif ( $cena_promo >= $cena_bazowa ) {
                    $bledy[] = 'Cena promocyjna musi być niższa niż obecna cena regularna produktu.';
                }
            }

            if ( empty($bledy) ) {
                $kolizja = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT id FROM {$tabela}
                         WHERE id <> %d
                           AND product_id = %d
                           AND status IN ('active', 'scheduled')
                           AND start_date < %s
                           AND end_date   > %s
                         LIMIT 1",
                        $id, $produkt_id, $koniec, $start
                    )
                );
                if ( $kolizja ) {
                    $bledy[] = 'Daty tej promocji nakładają się z inną już zaplanowaną promocją dla tego produktu.';
                }
            }

            if ( empty($bledy) ) {
                $znizka = mp_admin_oblicz_procent_znizki( $cena_bazowa, $cena_promo );
                $status     = mp_admin_status_z_dat( $start, $koniec, $teraz );
                $zmieniony_produkt = (int) $stara_promocja->product_id !== $produkt_id;
                $zmieniona_cena    = mp_admin_czy_cena_zmieniona( $stara_promocja->sale_price, $cena_promo );
                $nowy_etap_obnizki = $stara_promocja->status === 'active' && $status === 'active' && ( $zmieniony_produkt || $zmieniona_cena );
                $cena_odniesienia  = $cena_bazowa;

                if ( $nowy_etap_obnizki ) {
                    $cena_przed_zmiana = get_post_meta( $produkt_id, '_price', true );
                    $cena_odniesienia  = $cena_przed_zmiana !== '' ? $cena_przed_zmiana : $cena_bazowa;
                    $start             = $teraz;
                    $status            = 'active';
                } elseif ( $stara_promocja->status !== 'active' && $status === 'active' ) {
                    $cena_przed_zmiana = get_post_meta( $produkt_id, '_price', true );
                    $cena_odniesienia  = $cena_przed_zmiana !== '' ? $cena_przed_zmiana : $cena_bazowa;
                    $start             = $teraz;
                } elseif ( $stara_promocja->status === 'active' && $status === 'active' ) {
                    // Przy aktywnej promocji bez zmiany ceny nie pozwalamy przesuwać daty startu,
                    // bo to data startu wyznacza okres do obliczenia ceny Omnibus.
                    $start = $stara_promocja->start_date;
                }

                mp_admin_sprawdz_cene_promocyjna_omnibus( $produkt_id, $start, $cena_bazowa, $cena_promo, $ostrzezenia );

                if ( $status === 'expired' ) {
                    $bledy[] = 'Nie można zapisać promocji jako wygasłej przez formularz edycji.';
                } elseif ( empty( $bledy ) ) {
                    $wynik = $wpdb->update(
                        $tabela,
                        [
                            'product_id'       => $produkt_id,
                            'discount_percent' => $znizka,
                            'start_date'       => $start,
                            'end_date'         => $koniec,
                            'base_price'       => $cena_bazowa,
                            'sale_price'       => $cena_promo,
                            'status'           => $status,
                        ],
                        [ 'id' => $id ]
                    );

                    if ( $wynik === false ) {
                        $bledy[] = 'Nie udało się zapisać zmian promocji. Spróbuj ponownie.';
                    } else {
                        if ( $stara_promocja->status === 'active' && ( (int) $stara_promocja->product_id !== $produkt_id || $status !== 'active' ) ) {
                            mp_przywroc_cene( $stara_promocja->product_id );
                        }

                        $zapisz_punkt_odniesienia = $status === 'active' && ( $nowy_etap_obnizki || $stara_promocja->status !== 'active' );

                        if ( $zapisz_punkt_odniesienia && function_exists( 'mp_zapisz_historie_ceny' ) ) {
                            mp_zapisz_historie_ceny( $produkt_id, $cena_odniesienia, 'promo_reference_edit', $id, date( 'Y-m-d H:i:s', strtotime( $start ) - 1 ) );
                        }

                        if ( $status === 'active' ) {
                            mp_ustaw_cene_promo( $produkt_id, $cena_promo, $id );
                        }

                        delete_transient( 'mp_sold_promo_' . absint( $id ) );
                        echo '<div class="notice notice-success is-dismissible"><p>Promocja została zaktualizowana.</p></div>';
                    }
                }
            }

            mp_admin_wyswietl_ostrzezenia( $ostrzezenia );

            if ( ! empty($bledy) ) {
                foreach ( $bledy as $blad ) {
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($blad) . '</p></div>';
                }
            }
        }

        if ( $akcja === 'delete' ) {
            $id       = isset( $_POST['promo_id'] ) ? intval( $_POST['promo_id'] ) : 0;
            $promocja = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tabela} WHERE id = %d", $id ) );

            if ( $promocja ) {
                if ( $promocja->status === 'active' ) {
                    mp_przywroc_cene( $promocja->product_id );
                }
                $wpdb->delete( $tabela, [ 'id' => $id ] );
                echo '<div class="notice notice-success is-dismissible"><p>Promocja została usunięta.</p></div>';
            }
        }

        if ( $akcja === 'clear_expired' ) {
            $ile = $wpdb->query( "DELETE FROM {$tabela} WHERE status = 'expired'" );
            echo '<div class="notice notice-success is-dismissible"><p>Usunięto ' . intval($ile) . ' wygasłych promocji.</p></div>';
        }

        if ( $akcja === 'force_check' ) {
            mp_przetworz_promocje();
            echo '<div class="notice notice-info is-dismissible"><p>Sprawdzenie promocji wykonane.</p></div>';
        }

        if ( $akcja === 'reset_test_data' ) {
            $potwierdzenie = isset( $_POST['mp_reset_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['mp_reset_confirm'] ) ) : '';

            if ( $potwierdzenie !== 'RESET' ) {
                echo '<div class="notice notice-error is-dismissible"><p>Reset testowy przerwany. Aby go wykonać, trzeba wpisać dokładnie RESET.</p></div>';
            } else {
                $wynik = mp_admin_resetuj_dane_testowe();
                echo '<div class="notice notice-warning is-dismissible"><p>Reset testowy wykonany. Usunięto promocje: ' . esc_html( $wynik['promocje'] ) . ', wpisy historii cen: ' . esc_html( $wynik['historia'] ) . '. Aktualne ceny produktów zostały zapisane jako nowy punkt startowy historii.</p></div>';
            }
        }
    }

    $lista_produktow = function_exists('wc_get_products')
        ? wc_get_products( [ 'limit' => -1, 'status' => 'publish' ] )
        : [];
    $lista_promocji  = $wpdb->get_results( "SELECT * FROM {$tabela} ORDER BY created_at DESC" );
    $teraz           = current_time( 'mysql' );
    $promocja_do_edycji = null;

    if ( isset( $_GET['edit_promo'] ) ) {
        $edit_id = intval( wp_unslash( $_GET['edit_promo'] ) );
        $kandydat = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tabela} WHERE id = %d", $edit_id ) );

        if ( $kandydat && $kandydat->status !== 'expired' && strtotime( $kandydat->end_date ) > strtotime( $teraz ) ) {
            $promocja_do_edycji = $kandydat;
        }
    }

    $tryb_edycji = (bool) $promocja_do_edycji;
    $cena_promo_form = $tryb_edycji ? number_format( (float) $promocja_do_edycji->sale_price, 2, '.', '' ) : '';

    ?>
    <div class="wrap">
        <h1 style="display:flex;align-items:center;gap:10px;">
            Menedżer Promocji
            <form method="POST" style="margin:0;">
                <?php wp_nonce_field('mp_nonce'); ?>
                <input type="hidden" name="mp_akcja" value="force_check">
                <button type="submit" class="button" style="font-size:12px;height:auto;padding:4px 10px;">
                    Sprawdź teraz
                </button>
            </form>
            <form method="POST" style="margin:0;">
                <?php wp_nonce_field('mp_nonce'); ?>
                <input type="hidden" name="mp_akcja" value="clear_expired">
                <button type="submit" class="button" style="font-size:12px;height:auto;padding:4px 10px;color:#b91c1c;"
                        data-mp-confirm-title="Wyczyścić wygasłe promocje?"
                        data-mp-confirm-message="Ta akcja usunie z panelu wszystkie promocje ze statusem wygasła. Historia cen produktu pozostanie osobno w tabeli historii, chyba że użyjesz resetu testowego."
                        data-mp-confirm-action="Wyczyść wygasłe">
                    Wyczyść wygasłe
                </button>
            </form>
            <form method="POST" style="margin:0;">
                <?php wp_nonce_field('mp_nonce'); ?>
                <input type="hidden" name="mp_akcja" value="reset_test_data">
                <input type="hidden" name="mp_reset_confirm" value="">
                <button type="submit" class="button" style="font-size:12px;height:auto;padding:4px 10px;color:#7f1d1d;border-color:#fca5a5;"
                        data-mp-confirm-title="Reset testów"
                        data-mp-confirm-message="To wyczyści promocje i historię cen wtyczki oraz ustawi aktualne ceny jako nowy punkt startowy. Używaj tylko do testów."
                        data-mp-confirm-action="Wykonaj reset"
                        data-mp-confirm-require="RESET"
                        data-mp-confirm-target="mp_reset_confirm">
                    Reset testów
                </button>
            </form>
        </h1>

        <div style="display:grid;grid-template-columns:380px 1fr;gap:28px;margin-top:20px;align-items:start;">

            <div style="background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:24px;box-shadow:0 1px 3px rgba(0,0,0,.08);">
                <h2 style="margin-top:0;border-bottom:1px solid #eee;padding-bottom:12px;">
                    <?php echo $tryb_edycji ? 'Edytuj promocję' : 'Dodaj promocję'; ?>
                </h2>
                <?php if ( $tryb_edycji ) : ?>
                    <p style="margin-top:-4px;color:#646970;">
                        Zmiany w aktywnej promocji od razu aktualizują cenę produktu w WooCommerce.
                        Jeśli zmienisz cenę promocyjną aktywnej promocji, system potraktuje to jak nowy etap obniżki od momentu zapisu.
                        Bez zmiany ceny data startu aktywnej promocji pozostaje bez zmian, żeby nie zaburzać ceny Omnibus.
                    </p>
                <?php endif; ?>
                <form method="POST" action="<?php echo esc_url( admin_url( 'admin.php?page=menedzer-promocji' ) ); ?>">
                    <?php wp_nonce_field('mp_nonce'); ?>
                    <input type="hidden" name="mp_akcja" value="<?php echo $tryb_edycji ? 'edit' : 'add'; ?>">
                    <?php if ( $tryb_edycji ) : ?>
                        <input type="hidden" name="promo_id" value="<?php echo intval( $promocja_do_edycji->id ); ?>">
                    <?php endif; ?>

                    <p>
                        <label><strong>Produkt</strong></label><br>
                        <select name="product_id" required style="width:100%;margin-top:4px;">
                            <option value="">- wybierz produkt -</option>
                            <?php foreach ( $lista_produktow as $p ) : ?>
                                <option value="<?php echo $p->get_id(); ?>"
                                        data-price="<?php echo esc_attr( number_format( (float) $p->get_regular_price(), 2, '.', '' ) ); ?>"
                                        <?php selected( $tryb_edycji ? (int) $promocja_do_edycji->product_id : 0, $p->get_id() ); ?>>
                                    <?php echo esc_html( $p->get_name() ); ?>
                                    (<?php echo esc_html( wp_strip_all_tags( wc_price( $p->get_regular_price() ) ) ); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </p>

                    <p>
                        <label><strong>Cena promocyjna</strong></label><br>
                        <input type="number" name="sale_price"
                               min="0.01" step="0.01" required
                               placeholder="np. 20.00"
                               value="<?php echo esc_attr( $cena_promo_form ); ?>"
                               style="width:100%;margin-top:4px;">
                        <span class="description">Wpisz końcową cenę produktu po rabacie.</span>
                    </p>

                    <div id="mp-price-preview" style="margin:-4px 0 14px;padding:12px;border-radius:8px;background:#f6f7f7;border:1px solid #dcdcde;color:#3c434a;font-size:13px;line-height:1.5;">
                        <div>Obecna cena regularna: <strong data-mp-current-price>-</strong></div>
                        <div>Rabat od ceny regularnej: <strong data-mp-base-discount>-</strong></div>
                        <div style="color:#646970;">Procent na stronie produktu jest liczony osobno od ceny Omnibus.</div>
                    </div>

                    <input type="hidden" name="discount_percent" value="<?php echo $tryb_edycji ? esc_attr( (float) $promocja_do_edycji->discount_percent ) : ''; ?>" data-mp-discount-hidden>

                    <p>
                        <label><strong>Data i godzina startu</strong></label><br>
                        <input type="datetime-local" name="start_date" required
                               value="<?php echo $tryb_edycji ? esc_attr( mp_admin_format_datetime_local( $promocja_do_edycji->start_date ) ) : ''; ?>"
                               style="width:100%;margin-top:4px;">
                    </p>

                    <p>
                        <label><strong>Data i godzina końca</strong></label><br>
                        <input type="datetime-local" name="end_date" required
                               value="<?php echo $tryb_edycji ? esc_attr( mp_admin_format_datetime_local( $promocja_do_edycji->end_date ) ) : ''; ?>"
                               style="width:100%;margin-top:4px;">
                    </p>

                    <p style="margin-top:20px;">
                        <button type="submit" class="button button-primary" style="width:100%;height:40px;font-size:14px;">
                            <?php echo $tryb_edycji ? 'Zapisz zmiany' : 'Dodaj promocję'; ?>
                        </button>
                    </p>
                    <?php if ( $tryb_edycji ) : ?>
                        <p style="margin:0;">
                            <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=menedzer-promocji' ) ); ?>" style="width:100%;text-align:center;">
                                Anuluj edycję
                            </a>
                        </p>
                    <?php endif; ?>
                </form>
                <div class="mp-admin-modal" data-mp-confirm-modal hidden>
                    <div class="mp-admin-modal__backdrop" data-mp-modal-close></div>
                    <div class="mp-admin-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mp-confirm-title">
                        <div class="mp-admin-modal__header">
                            <span class="mp-admin-modal__eyebrow"><?php echo $tryb_edycji ? 'Edycja promocji' : 'Nowa promocja'; ?></span>
                            <h3 id="mp-confirm-title">Potwierdź szczegóły</h3>
                            <p>Sprawdź dane przed zapisaniem. Po zatwierdzeniu cena produktu zostanie zaktualizowana zgodnie z ustawieniami promocji.</p>
                        </div>
                        <div class="mp-admin-modal__message" data-mp-modal-message hidden></div>
                        <div class="mp-admin-modal__require" data-mp-modal-require-wrap hidden>
                            <label>
                                Wpisz <strong data-mp-modal-require-label>RESET</strong>, aby kontynuować
                                <input type="text" class="regular-text" data-mp-modal-require-input autocomplete="off">
                            </label>
                        </div>
                        <dl class="mp-admin-modal__summary">
                            <div><dt>Produkt</dt><dd data-mp-modal-product>-</dd></div>
                            <div><dt>Cena regularna</dt><dd data-mp-modal-base>-</dd></div>
                            <div><dt>Nowa cena promocyjna</dt><dd data-mp-modal-sale>-</dd></div>
                            <div><dt>Rabat od ceny regularnej</dt><dd data-mp-modal-discount>-</dd></div>
                            <div><dt>Start</dt><dd data-mp-modal-start>-</dd></div>
                            <div><dt>Koniec</dt><dd data-mp-modal-end>-</dd></div>
                        </dl>
                        <div class="mp-admin-modal__notice">
                            Na stronie klienta zostanie pokazana także najniższa cena z ostatnich 30 dni, wyliczona z historii cen.
                        </div>
                        <div class="mp-admin-modal__actions">
                            <button type="button" class="button" data-mp-modal-close>Anuluj</button>
                            <button type="button" class="button button-primary" data-mp-modal-confirm>
                                <?php echo $tryb_edycji ? 'Zapisz zmiany' : 'Dodaj promocję'; ?>
                            </button>
                        </div>
                    </div>
                </div>
                <style>
                .mp-admin-modal[hidden] { display: none; }
                .mp-admin-modal [hidden] { display: none !important; }
                .mp-admin-modal {
                    position: fixed;
                    inset: 0;
                    z-index: 100000;
                    display: grid;
                    place-items: center;
                    padding: 24px;
                    color: #1d2327;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
                }
                .mp-admin-modal__backdrop {
                    position: absolute;
                    inset: 0;
                    background: rgba(0, 0, 0, 0.32);
                }
                .mp-admin-modal__dialog {
                    position: relative;
                    width: min(520px, 100%);
                    overflow: hidden;
                    border: 1px solid #c3c4c7;
                    border-radius: 4px;
                    background: #fff;
                    box-shadow: 0 12px 35px rgba(0, 0, 0, 0.22);
                }
                .mp-admin-modal__header {
                    padding: 20px 24px 14px;
                    border-bottom: 1px solid #dcdcde;
                    background: #fff;
                }
                .mp-admin-modal__eyebrow {
                    display: inline-block;
                    margin-bottom: 8px;
                    color: #646970;
                    font-size: 12px;
                    font-weight: 600;
                    line-height: 1.4;
                }
                .mp-admin-modal__header h3 {
                    margin: 0 0 8px;
                    color: #1d2327;
                    font-size: 20px;
                    font-weight: 600;
                    line-height: 1.3;
                }
                .mp-admin-modal__header p {
                    margin: 0;
                    color: #50575e;
                    font-size: 13px;
                    line-height: 1.5;
                }
                .mp-admin-modal__message,
                .mp-admin-modal__require,
                .mp-admin-modal__summary,
                .mp-admin-modal__notice {
                    margin-right: 24px;
                    margin-left: 24px;
                }
                .mp-admin-modal__message {
                    margin-top: 18px;
                    margin-bottom: 18px;
                    padding: 12px;
                    border-left: 4px solid #2271b1;
                    background: #f6f7f7;
                    color: #1d2327;
                    font-size: 13px;
                    line-height: 1.5;
                }
                .mp-admin-modal__require {
                    margin-top: 14px;
                    margin-bottom: 18px;
                    color: #1d2327;
                    font-size: 13px;
                }
                .mp-admin-modal__require input {
                    display: block;
                    width: 100%;
                    margin-top: 6px;
                }
                .mp-admin-modal__summary {
                    display: grid;
                    margin-top: 18px;
                    margin-bottom: 18px;
                    border: 1px solid #dcdcde;
                    border-bottom: 0;
                    background: #fff;
                }
                .mp-admin-modal__summary div {
                    display: grid;
                    grid-template-columns: 170px minmax(0, 1fr);
                    gap: 12px;
                    padding: 10px 12px;
                    border-bottom: 1px solid #dcdcde;
                }
                .mp-admin-modal__summary dt {
                    color: #646970;
                    font-size: 13px;
                    font-weight: 600;
                }
                .mp-admin-modal__summary dd {
                    margin: 0;
                    color: #1d2327;
                    font-size: 13px;
                    font-weight: 600;
                    overflow-wrap: anywhere;
                }
                .mp-admin-modal__notice {
                    margin-bottom: 18px;
                    padding: 10px 12px;
                    border-left: 4px solid #72aee6;
                    background: #f0f6fc;
                    color: #1d2327;
                    font-size: 12px;
                    line-height: 1.5;
                }
                .mp-admin-modal__actions {
                    display: flex;
                    justify-content: flex-end;
                    gap: 8px;
                    padding: 14px 24px;
                    border-top: 1px solid #dcdcde;
                    background: #f6f7f7;
                }
                .mp-admin-modal__actions .button {
                    min-height: 32px;
                    border-radius: 3px;
                }
                .mp-admin-modal__actions .button-primary {
                    border-color: #2271b1;
                    background: #2271b1;
                    box-shadow: none;
                }
                @media (max-width: 520px) {
                    .mp-admin-modal {
                        padding: 12px;
                    }
                    .mp-admin-modal__header {
                        padding: 18px 18px 12px;
                    }
                    .mp-admin-modal__message,
                    .mp-admin-modal__require,
                    .mp-admin-modal__summary,
                    .mp-admin-modal__notice {
                        margin-right: 18px;
                        margin-left: 18px;
                    }
                    .mp-admin-modal__summary div {
                        grid-template-columns: 1fr;
                        gap: 4px;
                    }
                    .mp-admin-modal__actions {
                        flex-direction: column-reverse;
                        padding: 14px 18px;
                    }
                    .mp-admin-modal__actions .button {
                        width: 100%;
                    }
                }
                </style>
                <script>
                (function () {
                    var wrapper = document.currentScript.parentElement;
                    var form = wrapper ? wrapper.querySelector('form') : null;
                    if ( ! form ) return;

                    var productSelect = form.querySelector('select[name="product_id"]');
                    var saleInput = form.querySelector('input[name="sale_price"]');
                    var hiddenDiscount = form.querySelector('[data-mp-discount-hidden]');
                    var currentPrice = document.querySelector('[data-mp-current-price]');
                    var baseDiscount = document.querySelector('[data-mp-base-discount]');
                    var modal = wrapper ? wrapper.querySelector('[data-mp-confirm-modal]') : null;
                    var confirmButton = modal ? modal.querySelector('[data-mp-modal-confirm]') : null;
                    var closeButtons = modal ? modal.querySelectorAll('[data-mp-modal-close]') : [];
                    var modalTitle = modal ? modal.querySelector('#mp-confirm-title') : null;
                    var modalEyebrow = modal ? modal.querySelector('.mp-admin-modal__eyebrow') : null;
                    var modalIntro = modal ? modal.querySelector('.mp-admin-modal__header p') : null;
                    var modalSummary = modal ? modal.querySelector('.mp-admin-modal__summary') : null;
                    var modalNotice = modal ? modal.querySelector('.mp-admin-modal__notice') : null;
                    var modalMessage = modal ? modal.querySelector('[data-mp-modal-message]') : null;
                    var requireWrap = modal ? modal.querySelector('[data-mp-modal-require-wrap]') : null;
                    var requireLabel = modal ? modal.querySelector('[data-mp-modal-require-label]') : null;
                    var requireInput = modal ? modal.querySelector('[data-mp-modal-require-input]') : null;
                    var pendingForm = null;
                    var pendingRequire = '';
                    var pendingRequireTarget = '';
                    var formatter = new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' });

                    function setText(el, value) {
                        if ( el ) el.textContent = value;
                    }

                    function updatePreview() {
                        var option = productSelect ? productSelect.options[productSelect.selectedIndex] : null;
                        var base = option ? parseFloat(option.getAttribute('data-price')) : 0;
                        var sale = saleInput ? parseFloat(String(saleInput.value).replace(',', '.')) : 0;

                        if ( ! base || base <= 0 ) {
                            setText(currentPrice, '-');
                            setText(baseDiscount, '-');
                            if ( hiddenDiscount ) hiddenDiscount.value = '';
                            return;
                        }

                        setText(currentPrice, formatter.format(base));

                        if ( ! sale || sale <= 0 ) {
                            setText(baseDiscount, '-');
                            if ( hiddenDiscount ) hiddenDiscount.value = '';
                            return;
                        }

                        var discount = ((base - sale) / base) * 100;

                        if ( discount <= 0 ) {
                            setText(baseDiscount, 'cena promocyjna musi być niższa niż regularna');
                            if ( hiddenDiscount ) hiddenDiscount.value = '';
                            return;
                        }

                        var displayDiscount = Math.round(discount * 100) / 100;
                        setText(baseDiscount, '-' + displayDiscount.toLocaleString('pl-PL', { maximumFractionDigits: 2 }) + '%');
                        if ( hiddenDiscount ) hiddenDiscount.value = displayDiscount.toFixed(2);
                    }

                    function setModalText(selector, value) {
                        if ( ! modal ) return;
                        var el = modal.querySelector(selector);
                        if ( el ) el.textContent = value;
                    }

                    function closeModal() {
                        if ( modal ) modal.hidden = true;
                        pendingForm = null;
                        pendingRequire = '';
                        pendingRequireTarget = '';
                        if ( requireInput ) requireInput.value = '';
                    }

                    function openModal(summary) {
                        if ( ! modal ) return false;

                        pendingForm = summary.form || form;
                        pendingRequire = summary.require || '';
                        pendingRequireTarget = summary.requireTarget || '';
                        if ( modalEyebrow ) modalEyebrow.textContent = summary.mode === 'message' ? 'Potwierdzenie' : <?php echo wp_json_encode( $tryb_edycji ? 'Edycja promocji' : 'Nowa promocja' ); ?>;
                        if ( modalTitle ) modalTitle.textContent = summary.title || 'Potwierdź szczegóły';
                        if ( modalIntro ) modalIntro.textContent = summary.intro || 'Sprawdź dane przed zapisaniem. Po zatwierdzeniu cena produktu zostanie zaktualizowana zgodnie z ustawieniami promocji.';
                        if ( modalSummary ) modalSummary.hidden = summary.mode === 'message';
                        if ( modalNotice ) modalNotice.hidden = summary.mode === 'message';
                        if ( modalMessage ) {
                            modalMessage.textContent = summary.message || '';
                            modalMessage.hidden = summary.mode !== 'message';
                        }
                        if ( requireWrap ) requireWrap.hidden = ! pendingRequire;
                        if ( requireLabel ) requireLabel.textContent = pendingRequire || 'RESET';
                        if ( confirmButton ) {
                            confirmButton.textContent = summary.action || <?php echo wp_json_encode( $tryb_edycji ? 'Zapisz zmiany' : 'Dodaj promocję' ); ?>;
                            confirmButton.disabled = !! pendingRequire;
                        }
                        if ( requireInput ) requireInput.value = '';
                        setModalText('[data-mp-modal-product]', summary.productName);
                        setModalText('[data-mp-modal-base]', summary.baseText);
                        setModalText('[data-mp-modal-sale]', summary.saleText);
                        setModalText('[data-mp-modal-discount]', summary.discountText);
                        setModalText('[data-mp-modal-start]', summary.startText);
                        setModalText('[data-mp-modal-end]', summary.endText);
                        modal.hidden = false;

                        if ( pendingRequire && requireInput ) {
                            requireInput.focus();
                        } else if ( confirmButton ) {
                            confirmButton.focus();
                        }

                        return true;
                    }

                    if ( productSelect ) productSelect.addEventListener('change', updatePreview);
                    if ( saleInput ) saleInput.addEventListener('input', updatePreview);
                    closeButtons.forEach(function (button) {
                        button.addEventListener('click', closeModal);
                    });
                    if ( confirmButton ) {
                        confirmButton.addEventListener('click', function () {
                            var targetForm = pendingForm || form;
                            if ( pendingRequireTarget && pendingRequire ) {
                                var targetInput = targetForm.querySelector('[name="' + pendingRequireTarget + '"]');
                                if ( targetInput ) targetInput.value = pendingRequire;
                            }
                            targetForm.setAttribute('data-mp-confirmed', '1');
                            closeModal();
                            if ( typeof targetForm.requestSubmit === 'function' ) {
                                targetForm.requestSubmit();
                            } else {
                                targetForm.submit();
                            }
                        });
                    }
                    if ( requireInput ) {
                        requireInput.addEventListener('input', function () {
                            if ( confirmButton ) confirmButton.disabled = pendingRequire && requireInput.value !== pendingRequire;
                        });
                    }
                    document.addEventListener('keydown', function (event) {
                        if ( event.key === 'Escape' && modal && ! modal.hidden ) {
                            closeModal();
                        }
                    });
                    document.addEventListener('submit', function (event) {
                        var submitter = event.submitter;
                        if ( ! submitter || ! submitter.matches('[data-mp-confirm-title]') ) return;
                        if ( event.target.getAttribute('data-mp-confirmed') === '1' ) return;

                        event.preventDefault();
                        openModal({
                            mode: 'message',
                            form: event.target,
                            title: submitter.getAttribute('data-mp-confirm-title') || 'Potwierdzić akcję?',
                            intro: 'Ta akcja zostanie wykonana po potwierdzeniu.',
                            message: submitter.getAttribute('data-mp-confirm-message') || '',
                            action: submitter.getAttribute('data-mp-confirm-action') || 'Potwierdź',
                            require: submitter.getAttribute('data-mp-confirm-require') || '',
                            requireTarget: submitter.getAttribute('data-mp-confirm-target') || ''
                        });
                    }, true);
                    form.addEventListener('submit', function (event) {
                        if ( form.getAttribute('data-mp-confirmed') === '1' ) return;

                        updatePreview();

                        var option = productSelect ? productSelect.options[productSelect.selectedIndex] : null;
                        var productName = option && option.value ? option.textContent.replace(/\s+/g, ' ').trim() : 'nie wybrano';
                        var base = option ? parseFloat(option.getAttribute('data-price')) : 0;
                        var sale = saleInput ? parseFloat(String(saleInput.value).replace(',', '.')) : 0;
                        var startInput = form.querySelector('input[name="start_date"]');
                        var endInput = form.querySelector('input[name="end_date"]');
                        var discountText = baseDiscount ? baseDiscount.textContent : '-';
                        var summaryData = {
                            productName: productName,
                            baseText: base > 0 ? formatter.format(base) : '-',
                            saleText: sale > 0 ? formatter.format(sale) : '-',
                            discountText: discountText,
                            startText: startInput && startInput.value ? startInput.value.replace('T', ' ') : '-',
                            endText: endInput && endInput.value ? endInput.value.replace('T', ' ') : '-'
                        };

                        if ( openModal(summaryData) ) {
                            event.preventDefault();
                            return;
                        }

                        form.setAttribute('data-mp-confirmed', '1');
                    });
                    updatePreview();
                })();
                </script>
            </div>

            <div>
                <h2 style="margin-top:0;">Wszystkie promocje</h2>

                <?php if ( empty($lista_promocji) ) : ?>
                    <div style="background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:40px;text-align:center;color:#888;">
                        <p style="font-size:16px;margin:0;">Brak promocji. Dodaj pierwszą za pomocą formularza po lewej stronie.</p>
                    </div>
                <?php else : ?>

                <table class="wp-list-table widefat fixed striped" style="border-radius:8px;overflow:hidden;">
                    <thead>
                        <tr>
                            <th style="width:20%">Produkt</th>
                            <th style="width:8%">Rabat</th>
                            <th style="width:11%">Cena bazowa</th>
                            <th style="width:11%">Cena promo</th>
                            <th style="width:14%">Start</th>
                            <th style="width:14%">Koniec</th>
                            <th style="width:10%">Status</th>
                            <th style="width:12%"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $lista_promocji as $promocja ) :
                        $produkt = function_exists('wc_get_product') ? wc_get_product( $promocja->product_id ) : null;
                        $nazwa   = $produkt ? $produkt->get_name() : '(usunięty produkt #' . $promocja->product_id . ')';

                        if ( $promocja->status === 'blocked' ) {
                            $status_wyswietlany = 'blocked';
                        } elseif ( $promocja->status !== 'expired' ) {
                            if ( strtotime($promocja->end_date) <= strtotime($teraz) ) {
                                $status_wyswietlany = 'expired';
                            } elseif ( strtotime($promocja->start_date) <= strtotime($teraz) ) {
                                $status_wyswietlany = 'active';
                            } else {
                                $status_wyswietlany = 'scheduled';
                            }
                        } else {
                            $status_wyswietlany = 'expired';
                        }

                        $etykiety = [
                            'scheduled' => [ 'label' => 'Zaplanowana', 'color' => '#b45309', 'bg' => '#fef3c7' ],
                            'active'    => [ 'label' => 'Aktywna',     'color' => '#166534', 'bg' => '#dcfce7' ],
                            'blocked'   => [ 'label' => 'Zablokowana', 'color' => '#991b1b', 'bg' => '#fee2e2' ],
                            'expired'   => [ 'label' => 'Wygasła',     'color' => '#6b7280', 'bg' => '#f3f4f6' ],
                        ];
                        $etykieta = $etykiety[ $status_wyswietlany ];
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html( $nazwa ); ?></strong></td>
                            <td><strong style="color:#dc2626;">-<?php echo esc_html( number_format((float)$promocja->discount_percent, 2, ',', ' ') ); ?>%</strong></td>
                            <td><?php echo esc_html( number_format((float)$promocja->base_price, 2, ',', ' ') ); ?> zł</td>
                            <td><strong><?php echo esc_html( number_format((float)$promocja->sale_price, 2, ',', ' ') ); ?> zł</strong></td>
                            <td style="font-size:12px;"><?php echo esc_html( date('d.m.Y H:i', strtotime($promocja->start_date)) ); ?></td>
                            <td style="font-size:12px;"><?php echo esc_html( date('d.m.Y H:i', strtotime($promocja->end_date)) ); ?></td>
                            <td>
                                <span style="
                                    display:inline-block;
                                    padding:3px 8px;
                                    border-radius:20px;
                                    font-size:12px;
                                    font-weight:600;
                                    color:<?php echo $etykieta['color']; ?>;
                                    background:<?php echo $etykieta['bg']; ?>;
                                ">
                                    <?php echo $etykieta['label']; ?>
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                                    <?php if ( $status_wyswietlany !== 'expired' ) : ?>
                                        <a class="button button-small"
                                           href="<?php echo esc_url( admin_url( 'admin.php?page=menedzer-promocji&edit_promo=' . intval( $promocja->id ) ) ); ?>">
                                            Edytuj
                                        </a>
                                    <?php endif; ?>
                                <form method="POST" style="margin:0;">
                                    <?php wp_nonce_field('mp_nonce'); ?>
                                    <input type="hidden" name="mp_akcja" value="delete">
                                    <input type="hidden" name="promo_id"  value="<?php echo intval($promocja->id); ?>">
                                    <button type="submit" class="button button-small" style="color:#b91c1c;border-color:#fca5a5;"
                                            data-mp-confirm-title="Usunąć promocję?"
                                            data-mp-confirm-message="<?php echo esc_attr( 'Promocja dla produktu: ' . $nazwa . '. Jeśli promocja jest aktywna, cena produktu zostanie przywrócona.' ); ?>"
                                            data-mp-confirm-action="Usuń promocję">
                                        Usuń
                                    </button>
                                </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <?php endif; ?>
            </div>
        </div>

        <p style="margin-top:30px;color:#888;font-size:12px;">
            Menedżer Promocji v<?php echo MP_WERSJA; ?> &mdash;
            Cron sprawdza promocje co 5 minut. Użyj „Sprawdź teraz" jeśli chcesz natychmiastowej aktualizacji.
        </p>
    </div>
    <?php
}
