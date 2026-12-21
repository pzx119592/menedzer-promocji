<?php
/**
 * Plugin Name: Menedżer Promocji
 * Description: Zarządzanie promocjami czasowymi z licznikiem odliczania dla WooCommerce
 * Version:     1.4.9
 * Author:      Poradnik Informatyka
 * Text Domain: sale-manager
 */

// Zabezpieczenie - blokuje bezpośredni dostęp do pliku przez URL
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'MP_WERSJA', '1.4.9' );
define( 'MP_DB_WERSJA', '1.1.0' );
define( 'MP_TABELA', 'mp_promocje' ); // nazwa tabeli w bazie (bez prefiksu wp_)
define( 'MP_TABELA_HISTORIA_CEN', 'mp_historia_cen' );
define( 'MP_PLIK', __FILE__ ); // ścieżka do głównego pliku - potrzebna w baza-danych.php do rejestracji hooków aktywacji

// Dołączamy pozostałe pliki wtyczki
require_once plugin_dir_path( __FILE__ ) . 'includes/baza-danych.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ceny.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/panel-admina.php';
