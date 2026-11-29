<?php
/**
 * MK Transport Calculator V4 - Prix dégressif au m² (portage de v3-extended)
 *
 * Complète la logique "palette" (_palette_complete_v2, 1 unité achetée = 1 palette)
 * en rendant le PRIX de ce produit dégressif selon le nombre de palettes commandées :
 * plus le client commande de palettes, plus le prix au m² diminue, par paliers.
 *
 * Ne touche jamais aux frais de port (barème fixe géré par MK_V4_Calculator) :
 * la quantité panier reste "nombre de palettes" pour les deux systèmes, mais chacun
 * l'utilise indépendamment — prix produit ici, frais de transport côté calculateur.
 *
 * Promo WooCommerce : si le produit est en promo (dates respectées), le prix/m²
 * appliqué est le plus bas entre le prix du palier et le prix promo
 * (voir get_effective_price_per_m2()).
 *
 * Réutilise volontairement les clés meta de v3 (_degressive_enabled,
 * _degressive_surface_per_pallet, _degressive_tiers) : les produits déjà configurés
 * du temps de v3-extended reprennent leurs paliers existants sans ressaisie.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MK_V4_Degressive_Pricing {

    private static $instance = null;

    const ENABLED_META_KEY = '_degressive_enabled';
    const SURFACE_META_KEY = '_degressive_surface_per_pallet';
    const TIERS_META_KEY = '_degressive_tiers';

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('woocommerce_before_calculate_totals', [$this, 'apply_degressive_price'], 20, 1);
        add_filter('woocommerce_get_item_data', [$this, 'display_cart_info'], 10, 2);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_add_to_cart'], 10, 3);
    }

    public function is_degressive($product_id) {
        return get_post_meta($product_id, self::ENABLED_META_KEY, true) === 'yes';
    }

    public function get_config($product_id) {
        if (!$this->is_degressive($product_id)) {
            return null;
        }

        $surface = (int) get_post_meta($product_id, self::SURFACE_META_KEY, true);
        $tiers_json = get_post_meta($product_id, self::TIERS_META_KEY, true);
        $tiers = $tiers_json ? json_decode($tiers_json, true) : [];

        return [
            'surface_per_pallet' => $surface ?: 35,
            'tiers' => is_array($tiers) ? $tiers : [],
        ];
    }

    public function find_tier($tiers, $nb_palettes) {
        foreach ($tiers as $tier) {
            $min = (int) $tier['min_pallets'];
            $max = (int) $tier['max_pallets'];
            if ($nb_palettes >= $min && $nb_palettes <= $max) {
                return $tier;
            }
        }
        return null;
    }

    /**
     * Prix promo WooCommerce au m² si le produit est actuellement en promo
     * (is_on_sale() respecte les dates « du / au »), sinon null.
     *
     * Lu sur une instance fraîche du produit, en contexte 'view' : c'est le prix
     * affiché sur la fiche, y compris le prix de zone de WooCommerce Price Based
     * on Country (qui filtre les getters en contexte 'view'). L'objet produit du
     * panier n'est pas utilisé car son prix est réécrit par apply_degressive_price().
     */
    private function get_promo_price_per_m2($product_id) {
        $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;

        if (!$product || !$product->is_on_sale('view')) {
            return null;
        }

        $sale_price = (float) $product->get_sale_price('view');

        return $sale_price > 0 ? $sale_price : null;
    }

    /**
     * Prix/m² effectif pour un nombre de palettes : prix du palier, ou prix promo
     * s'il est plus bas. Le client paie toujours le prix le plus bas.
     * Utilisé par le calcul du prix panier ET par l'affichage panier.
     *
     * @return array|null ['price' => float, 'tier_price' => float, 'promo' => bool]
     *                    ou null si aucun palier ne correspond
     */
    private function get_effective_price_per_m2($product_id, $nb_palettes) {
        if ($nb_palettes <= 0) {
            return null;
        }

        $config = $this->get_config($product_id);

        if (!$config || empty($config['tiers'])) {
            return null;
        }

        $tier = $this->find_tier($config['tiers'], $nb_palettes);

        if (!$tier) {
            return null;
        }

        $tier_price  = (float) $tier['price_per_m2'];
        $promo_price = $this->get_promo_price_per_m2($product_id);
        $use_promo   = $promo_price !== null && $promo_price < $tier_price;

        return [
            'price'      => $use_promo ? $promo_price : $tier_price,
            'tier_price' => $tier_price,
            'promo'      => $use_promo,
        ];
    }

    /**
     * Prix/m² le plus bas possible : palier au volume le plus élevé, ou prix
     * promo s'il est plus bas.
     * Point d'entrée unique pour le widget "Prix le plus bas" (MK Lowest Price Widget).
     * Retourne null si le produit n'est pas dégressif ou n'a aucun palier configuré.
     */
    public function get_lowest_price_per_m2($product_id) {
        $config = $this->get_config($product_id);

        if (!$config || empty($config['tiers'])) {
            return null;
        }

        $prices = array_map(function ($tier) {
            return (float) $tier['price_per_m2'];
        }, $config['tiers']);

        $promo_price = $this->get_promo_price_per_m2($product_id);
        if ($promo_price !== null) {
            $prices[] = $promo_price;
        }

        return $prices ? min($prices) : null;
    }

    /**
     * Prix unitaire (par palette) à appliquer sur la ligne panier : surface d'une
     * palette x prix/m² effectif (palier correspondant au nombre de palettes
     * commandées, ou prix promo s'il est plus bas).
     * WooCommerce multiplie ensuite ce prix par la quantité (= nb de palettes)
     * pour obtenir le sous-total de la ligne.
     */
    public function calculate_unit_price($product_id, $nb_palettes) {
        $effective = $this->get_effective_price_per_m2($product_id, $nb_palettes);

        if ($effective === null) {
            return null;
        }

        $config = $this->get_config($product_id);

        return $config['surface_per_pallet'] * $effective['price'];
    }

    public function apply_degressive_price($cart) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $product_id = $cart_item['data']->get_id();
            $nb_palettes = (int) $cart_item['quantity'];

            $unit_price = $this->calculate_unit_price($product_id, $nb_palettes);

            if ($unit_price !== null) {
                $cart_item['data']->set_price($unit_price);
            }
        }
    }

    public function display_cart_info($item_data, $cart_item) {
        $product_id = $cart_item['data']->get_id();

        if (!$this->is_degressive($product_id)) {
            return $item_data;
        }

        $nb_palettes = (int) $cart_item['quantity'];
        $config = $this->get_config($product_id);
        $effective = $this->get_effective_price_per_m2($product_id, $nb_palettes);

        if (!$config || $effective === null) {
            return $item_data;
        }

        $m2 = $nb_palettes * $config['surface_per_pallet'];
        $item_data[] = [
            'key' => 'Surface',
            'value' => sprintf(
                '%d m² (%d palette%s) — %s/m²%s',
                $m2,
                $nb_palettes,
                $nb_palettes > 1 ? 's' : '',
                wc_price($effective['price']),
                $effective['promo'] ? ' (prix promo)' : ''
            ),
        ];

        return $item_data;
    }

    /**
     * Bloque l'ajout au panier si la quantité (nb de palettes) ne correspond à
     * aucun palier configuré — cohérent avec "vendu par palette complète,
     * pas de vente au détail".
     */
    public function validate_add_to_cart($passed, $product_id, $quantity) {
        if (!$this->is_degressive($product_id)) {
            return $passed;
        }

        $config = $this->get_config($product_id);

        if (!$config || empty($config['tiers'])) {
            return $passed;
        }

        if (!$this->find_tier($config['tiers'], (int) $quantity)) {
            wc_add_notice('Quantité invalide : ce produit se commande par palette complète, merci de choisir un nombre de palettes valide.', 'error');
            return false;
        }

        return $passed;
    }
}
