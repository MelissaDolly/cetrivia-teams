<?php
/**
 * Plugin Name: NTL Teams – Ownership, Membership & Claims (ACF-aware)
 * Description: Uses existing ntl_team CPT with ACF 'team_id' meta. One owner per user, multi-team membership, 5-digit code generation, claim workflow, WPUF Account tab, DB sync, captain field, registration-time rename history, and email invitations.
 * Version: 1.2.0
 * Author: Melissa + Max
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class NTL_Teams_ACF_Aware {

    // === Config: adjust if your field/meta names differ ===
    const TEAM_CPT            = 'ntl_team';
    const REG_FIELD_TEAM_ID   = 'team_id';   // registration field slug for Team ID
    const REG_FIELD_TEAM_NAME = 'team_name'; // registration field slug for Team Name

    // NEW: league taxonomy + shows CPT + work order meta key
    const TAX_LEAGUE          = 'league'; // <-- adjust to your real league taxonomy slug
    const SHOW_CPT            = 'show';   // <-- adjust to your Show CPT slug
    const META_WORK_ORDER_DATES = 'show_info_work_order_dates'; // ACF group "show_info" + field "work_order_dates"

    // Team post meta (ACF stores these as post meta; we use core get_post_meta/update_post_meta)
    const META_TEAM_ID     = 'team_id';               // 5-digit code or imported team id (string)
    const META_MEMBERS     = 'team_member_user_ids';  // array<int>
    const META_EMAILS      = 'team_emails';           // array<string> allowed to auto-claim / invited

    // User meta keys
    const USER_META_TEAMS  = 'ntl_team_member_of';    // array<int> (membership list)

    // Claims CPT (for pending approvals, still used when someone claims a team)
    const CLAIM_CPT        = 'ntl_team_claim';

    // DB table that mirrors ntl_teams sheet (WITHOUT $wpdb->prefix)
    const DB_TABLE_TEAMS   = 'ynx_ntl_teams'; // final table name will be {$wpdb->prefix} . 'ynx_ntl_teams'

    // ACF user field name on ntl_team for the captain (we store via core meta 'captain')
    const ACF_CAPTAIN_FIELD = 'captain';

    public function __construct() {
        add_action('init', [$this, 'register_claim_cpt']);
        register_activation_hook(__FILE__, [$this, 'activate']);

        // Registration flow (works for WP core + WPUF)
        add_action('user_register', [$this, 'handle_user_register'], 10, 1);

        // Owner approve/deny links for claims
        add_action('init', [$this, 'handle_claim_action_links']);

        // Minimal dashboard
        add_shortcode('ntl_my_team', [$this, 'shortcode_my_team']);
        add_action('init', [$this, 'handle_dashboard_posts']);

        // NEW: WPUF Dashboard tab content
        add_action('wpuf_account_content_dashboard', [$this, 'render_account_dashboard'], 10, 2);
    }

    public function register_claim_cpt() {
        register_post_type(self::CLAIM_CPT, [
            'label' => 'NTL Team Claims',
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'edit.php?post_type=' . self::TEAM_CPT,
            'supports' => ['title'],
        ]);
    }

    public function activate() {
        $this->register_claim_cpt();
        flush_rewrite_rules();
    }

    /* ========= Helpers: team & user meta ========= */

    private function get_user_owned_team_id($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) return 0;

        $teams = get_posts([
            'post_type'      => self::TEAM_CPT,
            'post_status'    => ['publish','draft','pending'],
            'meta_key'       => 'captain',
            'meta_value'     => $user_id,
            'fields'         => 'ids',
            'numberposts'    => 1,
            'no_found_rows'  => true,
        ]);

        return !empty($teams) ? (int) $teams[0] : 0;
    }

    private function set_user_owned_team_id($user_id, $team_id) {
        // Wrapper around set_team_owner() so ownership stays driven by 'captain' meta.
        $user_id = (int) $user_id;
        $team_id = (int) $team_id;

        if ($team_id) {
            // Make this user the captain/owner of that team
            $this->set_team_owner($team_id, $user_id);
        } else {
            // Clear this user as captain from any team they own
            if (!$user_id) return;

            $teams = get_posts([
                'post_type'      => self::TEAM_CPT,
                'post_status'    => ['publish','draft','pending'],
                'meta_key'       => 'captain',
                'meta_value'     => $user_id,
                'fields'         => 'ids',
                'numberposts'    => -1,
                'no_found_rows'  => true,
            ]);

            foreach ($teams as $tid) {
                delete_post_meta($tid, 'captain');
            }
        }
    }

    private function get_user_memberships($user_id) {
        $arr = get_user_meta($user_id, self::USER_META_TEAMS, true);
        return is_array($arr) ? array_map('intval', $arr) : [];
    }

    private function set_user_memberships($user_id, array $team_ids) {
        update_user_meta(
            $user_id,
            self::USER_META_TEAMS,
            array_values(array_unique(array_map('intval', $team_ids)))
        );
    }

    private function add_user_membership($user_id, $team_id) {
        $teams = $this->get_user_memberships($user_id);
        if (!in_array((int)$team_id, $teams, true)) {
            $teams[] = (int)$team_id;
            $this->set_user_memberships($user_id, $teams);
        }
    }

    private function remove_user_membership($user_id, $team_id) {
        $teams = $this->get_user_memberships($user_id);
        $teams = array_values(array_diff($teams, [(int)$team_id]));
        $this->set_user_memberships($user_id, $teams);
    }

    private function get_team_owner($team_id) {
        $team_id = (int) $team_id;
        if (!$team_id) return 0;

        $captain = (int) get_post_meta($team_id, 'captain', true);

        // Only treat as owner if the user still exists
        if ($captain && get_userdata($captain)) {
            return $captain;
        }

        return 0;
    }

    private function set_team_owner($team_id, $user_id) {
        $team_id = (int) $team_id;
        $user_id = (int) $user_id;
        if (!$team_id) return;

        // OPTIONAL: enforce that one user can only be captain of one team
        if ($user_id) {
            $other_teams = get_posts([
                'post_type'      => self::TEAM_CPT,
                'post_status'    => ['publish','draft','pending'],
                'meta_key'       => 'captain',
                'meta_value'     => $user_id,
                'fields'         => 'ids',
                'numberposts'    => -1,
                'no_found_rows'  => true,
            ]);

            foreach ($other_teams as $tid) {
                if ((int) $tid === $team_id) continue;
                delete_post_meta($tid, 'captain');
            }
        }

        if ($user_id) {
            update_post_meta($team_id, 'captain', $user_id);
        } else {
            delete_post_meta($team_id, 'captain');
        }
    }

    private function get_team_members($team_id) {
        $arr = get_post_meta($team_id, self::META_MEMBERS, true);
        return is_array($arr) ? array_map('intval', $arr) : [];
    }

    private function set_team_members($team_id, array $user_ids) {
        update_post_meta(
            $team_id,
            self::META_MEMBERS,
            array_values(array_unique(array_map('intval', $user_ids)))
        );
    }

    private function add_member_to_team($user_id, $team_id) {
        $members = $this->get_team_members($team_id);
        if (!in_array((int)$user_id, $members, true)) {
            $members[] = (int)$user_id;
            $this->set_team_members($team_id, $members);
        }
        $this->add_user_membership($user_id, $team_id);
    }

    private function remove_member_from_team($user_id, $team_id) {
        $members = $this->get_team_members($team_id);
        $members = array_values(array_diff($members, [(int)$user_id]));
        $this->set_team_members($team_id, $members);
        $this->remove_user_membership($user_id, $team_id);
    }

    private function get_team_emails($team_id) {
        $list = get_post_meta($team_id, self::META_EMAILS, true);
        if (!is_array($list)) {
            $list = (array) $list;
        }
        $list = array_filter(array_map(function($e) {
            return strtolower(trim((string) $e));
        }, $list));
        return array_values(array_unique($list));
    }

    private function set_team_emails($team_id, array $emails) {
        $emails = array_filter(array_map(function($e) {
            return strtolower(trim((string) $e));
        }, $emails));
        update_post_meta($team_id, self::META_EMAILS, array_values(array_unique($emails)));
    }

    private function find_team_by_code($code) {
        $code = strtoupper(trim((string)$code));
        if ($code === '') return 0;
        $teams = get_posts([
            'post_type'   => self::TEAM_CPT,
            'post_status' => 'any',
            'meta_key'    => self::META_TEAM_ID,
            'meta_value'  => $code,
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);
        return !empty($teams) ? (int)$teams[0] : 0;
    }

    private function generate_unique_team_code() {
        do {
            $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            $exists = get_posts([
                'post_type'   => self::TEAM_CPT,
                'post_status' => 'any',
                'meta_key'    => self::META_TEAM_ID,
                'meta_value'  => $code,
                'fields'      => 'ids',
                'numberposts' => 1,
            ]);
        } while (!empty($exists));
        return $code;
    }

    private function email_matches_team($team_id, $email) {
        $email = strtolower(trim((string) $email));
        if ($email === '') return false;

        $team_id = (int) $team_id;
        if (!$team_id) return false;

        // 1) Check stored team_emails meta
        $emails = $this->get_team_emails($team_id);
        if (!empty($emails) && in_array($email, $emails, true)) {
            return true;
        }

        // 2) Fallback: current captain/owner’s email, if any
        $owner = $this->get_team_owner($team_id);
        if ($owner) {
            $owner_user = get_userdata($owner);
            if ($owner_user && $owner_user->user_email) {
                $owner_email = strtolower(trim($owner_user->user_email));
                if ($owner_email === $email) {
                    $emails[] = $owner_email;
                    $this->set_team_emails($team_id, $emails);
                    return true;
                }
            }
        }

        // 3) Fallback to ynx_ntl_teams DB (imported from Smartsheet)
        $code = get_post_meta($team_id, self::META_TEAM_ID, true);
        $code = trim((string) $code);
        if ($code !== '') {
            $row = $this->get_db_team_row_by_code($code);
            if ($row) {
                $db_email = '';
                if (isset($row['primary_email'])) {
                    $db_email = strtolower(trim((string) $row['primary_email']));
                } elseif (isset($row['primary_email_address'])) {
                    $db_email = strtolower(trim((string) $row['primary_email_address']));
                }

                if ($db_email !== '' && $db_email === $email) {
                    $emails[] = $db_email;
                    $this->set_team_emails($team_id, $emails);
                    return true;
                }
            }
        }

        return false;
    }

        /**
     * Teams to show in the "My Team – Recent Activity" block.
     * Owner team first, then other memberships. Limited to first 3.
     */
    private function get_user_team_ids_for_activity($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return [];
        }

        $owned_id   = $this->get_user_owned_team_id($user_id);
        $member_ids = $this->get_user_memberships($user_id);
        $member_ids = array_values(array_unique(array_map('intval', $member_ids)));

        // Make sure owned team is first in the list
        $teams = [];
        if ($owned_id) {
            $teams[] = $owned_id;
        }
        foreach ($member_ids as $tid) {
            if ($tid && $tid !== $owned_id) {
                $teams[] = $tid;
            }
        }

        // Only show a small number of teams in the dashboard
        return array_slice($teams, 0, 3);
    }


        /**
     * Primary team for a user: prefer owned team, then first team they’re a member of.
     */
    private function get_user_primary_team_id($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) return 0;

        $owned_id = $this->get_user_owned_team_id($user_id);
        if ($owned_id) return $owned_id;

        $member_of = $this->get_user_memberships($user_id);
        $member_of = array_values(array_unique(array_map('intval', $member_of)));

        return !empty($member_of) ? (int) $member_of[0] : 0;
    }

    /**
     * League/market terms (IDs) for a user, based on their primary team.
     */
    private function get_user_market_term_ids($user_id) {
        $team_id = $this->get_user_primary_team_id($user_id);
        if (!$team_id) return [];

        $terms = wp_get_post_terms($team_id, self::TAX_LEAGUE, [
            'fields' => 'ids',
        ]);

        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        return array_map('intval', $terms);
    }

    /**
     * Build a flat list of upcoming show "instances" (per date) for the given league terms.
     * Returns array of [ 'show_id' => int, 'date' => 'Y-m-d' ] sorted ascending by date.
     */
    private function get_market_upcoming_show_instances(array $league_term_ids, $limit = 5) {
        $league_term_ids = array_values(array_unique(array_map('intval', $league_term_ids)));
        if (empty($league_term_ids)) {
            return [];
        }

        $q = new WP_Query([
            'post_type'      => self::SHOW_CPT,
            'post_status'    => ['publish'],
            'posts_per_page' => 50, // enough to find a few upcoming dates
            'tax_query'      => [
                [
                    'taxonomy'         => self::TAX_LEAGUE,
                    'field'            => 'term_id',
                    'terms'            => $league_term_ids,
                    'include_children' => true,
                ],
            ],
            'no_found_rows'  => true,
        ]);

        if (!$q->have_posts()) {
            return [];
        }

        $today      = current_time('Y-m-d');
        $instances  = [];

        while ($q->have_posts()) {
            $q->the_post();
            $show_id   = get_the_ID();
            $dates_str = (string) get_post_meta($show_id, self::META_WORK_ORDER_DATES, true);
            if ($dates_str === '') continue;

            $dates = array_filter(array_map('trim', explode(',', $dates_str)));
            if (empty($dates)) continue;

            foreach ($dates as $d) {
                // crude but fine because Y-m-d string compare matches chronological order
                if ($d < $today) {
                    continue;
                }
                $instances[] = [
                    'show_id' => $show_id,
                    'date'    => $d,
                ];
            }
        }
        wp_reset_postdata();

        if (empty($instances)) {
            return [];
        }

        usort($instances, function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });

        return array_slice($instances, 0, $limit);
    }

     /**
     * WPUF "Dashboard" tab content.
     */
    public function render_account_dashboard($sections = [], $current_section = '') {
        if (!is_user_logged_in()) {
            echo '<p>Please log in to see your dashboard.</p>';
            return;
        }

        $user_id        = get_current_user_id();
        $market_term_ids = $this->get_user_market_term_ids($user_id);

        ?>
        <div class="ntl-dashboard">
            <h2>My NTL Dashboard</h2>

            <?php if (empty($market_term_ids)) : ?>
                <p>Once you join or create a team, you’ll see upcoming shows and news for your market here.</p>
            <?php else : ?>

                <div class="ntl-dashboard-grid">

                    <!-- Upcoming Shows -->
                    <section class="ntl-dash-panel ntl-dash-panel--shows">
                        <h3>Upcoming Shows in Your Market</h3>
                        <?php
                        $instances = $this->get_market_upcoming_show_instances($market_term_ids, 5);

                        if (empty($instances)) :
                            ?>
                            <p>No upcoming shows are scheduled for your market yet.</p>
                        <?php
                        else :
                            echo '<ul class="ntl-dash-list ntl-dash-list--shows">';
                            foreach ($instances as $inst) {
                                $show_id = (int) $inst['show_id'];
                                $date    = $inst['date'];

                                $ts   = strtotime($date);
                                $nice = $ts ? date_i18n('M j, Y', $ts) : esc_html($date);

                                $title = get_the_title($show_id);
                                $link  = get_permalink($show_id);

                                echo '<li>';
                                echo '<strong>' . esc_html($nice) . '</strong> – ';
                                if ($link) {
                                    echo '<a href="' . esc_url($link) . '">'
                                         . esc_html($title) . '</a>';
                                } else {
                                    echo esc_html($title);
                                }
                                echo '</li>';
                            }
                            echo '</ul>';
                        endif;
                        ?>
                    </section>

                    <!-- Market News -->
                    <section class="ntl-dash-panel ntl-dash-panel--news">
                        <h3>Recent News for Your Market</h3>
                        <?php
                        $news_posts = $this->get_market_news_posts($market_term_ids, 5);

                        if (empty($news_posts)) :
                            ?>
                            <p>No recent news posts for your market yet.</p>
                        <?php
                        else :
                            echo '<ul class="ntl-dash-list ntl-dash-list--news">';
                            foreach ($news_posts as $p) {
                                $title = get_the_title($p);
                                $link  = get_permalink($p);
                                $date  = get_the_date('', $p);

                                echo '<li>';
                                if ($link) {
                                    echo '<a href="' . esc_url($link) . '">'
                                         . esc_html($title) . '</a>';
                                } else {
                                    echo esc_html($title);
                                }
                                echo ' <span class="ntl-dash-meta">(' . esc_html($date) . ')</span>';
                                echo '</li>';
                            }
                            echo '</ul>';
                        endif;
                        ?>
                    </section>

                </div><!-- /.ntl-dashboard-grid -->

                <?php
                // My Team – Recent Activity (scores) placeholder for now.
                $this->render_team_recent_activity_block($user_id);
                ?>

            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Recent "news" posts for this market (league taxonomy on standard posts).
     */
    private function get_market_news_posts(array $league_term_ids, $limit = 5) {
        $league_term_ids = array_values(array_unique(array_map('intval', $league_term_ids)));
        if (empty($league_term_ids)) {
            return [];
        }

        $q = new WP_Query([
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'tax_query'      => [
                [
                    'taxonomy'         => self::TAX_LEAGUE,
                    'field'            => 'term_id',
                    'terms'            => $league_term_ids,
                    'include_children' => true,
                ],
            ],
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        ]);

        if (!$q->have_posts()) {
            return [];
        }

        $posts = [];
        while ($q->have_posts()) {
            $q->the_post();
            $posts[] = get_post(get_the_ID());
        }
        wp_reset_postdata();

        return $posts;
    }

        /**
     * "My Team – Recent Activity" block on the Dashboard.
     * Uses CE_NTL_Smartsheet_Importer::get_scores_raw() and shows
     * the most recent scores for each of the user's teams (up to 3),
     * limited to the latest NTL Season.
     */
    private function render_team_recent_activity_block($user_id) {
        $user_id = (int) $user_id;

        $team_ids = $this->get_user_team_ids_for_activity($user_id);
        ?>
        <section class="ntl-dash-panel ntl-dash-panel--team-activity">
            <h3>My Team – Recent Activity</h3>
        <?php

        if (empty($team_ids)) {
            echo '<p>You’re not linked to any teams yet. Once you join or create a team, your recent scores will show here.</p>';
            echo '</section>';
            return;
        }

        // Determine latest NTL Season (same logic as [ntl_scores] shortcode)
        $season_term = null;
        $terms       = get_terms([
            'taxonomy'   => 'ntl-season',
            'hide_empty' => false,
            'orderby'    => 'id',
            'order'      => 'DESC',
            'number'     => 1,
        ]);
        if (!is_wp_error($terms) && !empty($terms)) {
            $season_term = $terms[0];
        }
        $season_id = $season_term ? (int) $season_term->term_id : 0;

        if (!class_exists('CE_NTL_Smartsheet_Importer')) {
            echo '<p>Scores are temporarily unavailable. Please check back later.</p>';
            echo '</section>';
            return;
        }

        $imp = new CE_NTL_Smartsheet_Importer();
        $max_rows_per_team = 5;

        foreach ($team_ids as $pid) {
            $pid = (int) $pid;
            if (!$pid || get_post_type($pid) !== self::TEAM_CPT) continue;

            // Team name logic matches ce_ntl_team_ajax()
            $team_name = get_the_title($pid);
            if ($team_name === '' || strcasecmp($team_name, 'UNDECIDED') === 0 || preg_match('/^Team\s+\d+$/i', $team_name)) {
                $last = get_post_meta($pid, '_ce_last_team_title', true);
                if ($last) {
                    $team_name = (string) $last;
                }
            }

            $scores = $imp->get_scores_raw($pid);

            $rows = [];
            if (is_array($scores)) {
                foreach ($scores as $s) {
                    $s_season = (int)($s[CE_NTL_Smartsheet_Importer::ACF_SCORE_SEASON_KEY] ?? $s['score_season'] ?? 0);
                    if ($season_id && $s_season !== $season_id) {
                        continue; // only show latest season
                    }

                    // Date parsing (same as ce_ntl_team_ajax)
                    $raw = (string)($s[CE_NTL_Smartsheet_Importer::ACF_SCORE_DATE_KEY] ?? $s['score_date'] ?? '');
                    $dt  = preg_match('/^\d{8}$/', $raw)
                        ? DateTime::createFromFormat('Ymd', $raw)
                        : (DateTime::createFromFormat('d/m/Y', $raw) ?: date_create($raw));

                    if (!$dt) {
                        continue;
                    }

                    $ts = $dt->getTimestamp();
                    $display_date = $dt->format('l F j, Y');

                    $venue_id   = (int)($s[CE_NTL_Smartsheet_Importer::ACF_SCORE_VENUE_KEY] ?? $s['score_venue'] ?? 0);
                    $venue_name = $venue_id ? get_term_field('name', $venue_id, 'venue') : '';
                    if (is_wp_error($venue_name)) {
                        $venue_name = '';
                    }

                    $score_val = (float)($s[CE_NTL_Smartsheet_Importer::ACF_SCORE_SCORE_KEY] ?? $s['score_score'] ?? 0);

                    $rows[] = [
                        'ts'    => $ts,
                        'date'  => $display_date,
                        'venue' => (string)$venue_name,
                        'score' => $score_val,
                    ];
                }
            }

            // Sort newest first
            if (!empty($rows)) {
                usort($rows, function ($a, $b) {
                    return $b['ts'] <=> $a['ts'];
                });
                $rows = array_slice($rows, 0, $max_rows_per_team);
            }

            echo '<div class="ntl-team-activity">';
            echo '<h4>' . esc_html($team_name);
            if ($season_term) {
                echo ' <span class="ntl-dash-meta">(' . esc_html($season_term->name) . ')</span>';
            }
            echo '</h4>';

            if (empty($rows)) {
                echo '<p>No scores recorded yet for this season.</p>';
            } else {
                echo '<table class="ntl-dash-table ntl-dash-table--team-activity">';
                echo '<thead><tr>';
                echo '<th>Date</th><th>Venue</th><th>Score</th>';
                echo '</tr></thead><tbody>';
                foreach ($rows as $r) {
                    echo '<tr>';
                    echo '<td>' . esc_html($r['date']) . '</td>';
                    echo '<td>' . esc_html($r['venue']) . '</td>';
                    echo '<td>' . esc_html((string)$r['score']) . '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table>';
            }

            echo '</div>'; // .ntl-team-activity
        }

        echo '</section>';
    }



    /**
     * Get ntl_teams DB row by team code (team_id). Returns assoc array or null.
     */
    private function get_db_team_row_by_code($code) {
        global $wpdb;

        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        $table = $wpdb->prefix . self::DB_TABLE_TEAMS;

        $exists = $wpdb->get_var($wpdb->prepare(
            "SHOW TABLES LIKE %s",
            $table
        ));
        if ($exists !== $table) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE team_id = %s LIMIT 1",
                $code
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * Add a previous team name to the ACF repeater "past_team_names".
     * Repeater field name: past_team_names
     * Sub field name: past_team_name
     */
    private function add_past_team_name($team_post_id, $old_name) {
        $old_name = trim((string) $old_name);
        if ($old_name === '') {
            return;
        }

        if (!function_exists('get_field') || !function_exists('update_field')) {
            return;
        }

        $rows = get_field('past_team_names', $team_post_id);
        if (!is_array($rows)) {
            $rows = [];
        }

        foreach ($rows as $row) {
            if (isset($row['past_team_name']) && trim((string) $row['past_team_name']) === $old_name) {
                return;
            }
        }

        $rows[] = [
            'past_team_name' => $old_name,
        ];

        update_field('past_team_names', $rows, $team_post_id);
    }

    /* ========= Team create using existing schema ========= */

    private function create_team_for_user($user_id, $team_name = '') {
        $user_id = (int) $user_id;

        // Enforce single ownership: user can own only one team (via captain)
        if ($this->get_user_owned_team_id($user_id)) {
            return 0;
        }

        $user  = get_userdata($user_id);
        $title = $team_name ?: ($user ? $user->display_name . "'s Team" : 'New Team');

        $team_id = wp_insert_post([
            'post_type'   => self::TEAM_CPT,
            'post_status' => 'publish',
            'post_title'  => $title,
        ]);
        if (is_wp_error($team_id) || !$team_id) return 0;

        // Generate and store unique 5-digit team_id
        $code = $this->generate_unique_team_code();
        update_post_meta($team_id, self::META_TEAM_ID, $code);

        // Make this user the captain/owner (writes to 'captain' meta)
        $this->set_team_owner($team_id, $user_id);

        // Membership
        $this->add_member_to_team($user_id, $team_id);

        // Seed allowed emails with owner
        if ($user && $user->user_email) {
            $this->set_team_emails($team_id, [ $user->user_email ]);
        }

        return (int) $team_id;
    }

    /* ========= Registration hook (WP core + WPUF) =========
       Expects fields named REG_FIELD_TEAM_ID and REG_FIELD_TEAM_NAME
    */
    public function handle_user_register($user_id) {
        $user_id = (int) $user_id;
        $user    = get_userdata($user_id);
        $email   = $user ? strtolower(trim($user->user_email)) : '';

        $posted_team_code = isset($_POST[self::REG_FIELD_TEAM_ID])   ? sanitize_text_field($_POST[self::REG_FIELD_TEAM_ID])   : '';
        $posted_team_name = isset($_POST[self::REG_FIELD_TEAM_NAME]) ? sanitize_text_field($_POST[self::REG_FIELD_TEAM_NAME]) : '';

        // If already linked to a team (as owner or member), bail
        if ($this->get_user_owned_team_id($user_id) || !empty($this->get_user_memberships($user_id))) {
            return;
        }

        // CASE A: No Team ID entered => create a brand new team and make them captain
        if ($posted_team_code === '') {
            $this->create_team_for_user($user_id, $posted_team_name);
            return;
        }

        // CASE B: Team ID entered
        $team_id = $this->find_team_by_code($posted_team_code);

        // Unknown code => create a new team, user becomes captain
        if (!$team_id) {
            $this->create_team_for_user($user_id, $posted_team_name);
            return;
        }

        // Known code => if email is authorized, join and possibly become captain
        if ($this->email_matches_team($team_id, $email)) {
            // Always join as member
            $this->add_member_to_team($user_id, $team_id);

            // If no captain/owner yet, make THIS user the captain
            $current_owner = $this->get_team_owner($team_id);
            if (!$current_owner) {
                $this->set_team_owner($team_id, $user_id);
            }
        } else {
            // Email doesn't match allowed list => create a pending claim (owner approves)
            $claim_id = $this->create_claim($user_id, $team_id);
            if ($claim_id) {
                $this->notify_owner_of_claim($team_id, $claim_id);
            }
        }
    }

    /* ========= Claims workflow ========= */

    private function create_claim($user_id, $team_id) {
        // Avoid duplicate pending claim from the same user to same team
        $existing = get_posts([
            'post_type'   => self::CLAIM_CPT,
            'post_status' => 'any',
            'meta_query'  => [
                ['key' => 'user_id', 'value' => (int)$user_id, 'compare' => '='],
                ['key' => 'team_id', 'value' => (int)$team_id, 'compare' => '='],
                ['key' => 'status',  'value' => 'pending',   'compare' => '='],
            ],
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);
        if (!empty($existing)) return (int)$existing[0];

        $claim_id = wp_insert_post([
            'post_type'   => self::CLAIM_CPT,
            'post_status' => 'publish',
            'post_title'  => 'Claim: U' . (int)$user_id . '→T' . (int)$team_id,
        ]);
        if (is_wp_error($claim_id) || !$claim_id) return 0;

        update_post_meta($claim_id, 'user_id', (int)$user_id);
        update_post_meta($claim_id, 'team_id', (int)$team_id);
        update_post_meta($claim_id, 'status', 'pending');
        update_post_meta($claim_id, 'token', wp_generate_uuid4());
        return (int)$claim_id;
    }

    private function notify_owner_of_claim($team_id, $claim_id) {
        $owner_id = $this->get_team_owner($team_id);
        if (!$owner_id) return;
        $owner = get_userdata($owner_id);
        if (!$owner || empty($owner->user_email)) return;

        $approve_url = add_query_arg([
            'ntl_claim' => (int)$claim_id,
            'action'    => 'approve',
            '_wpnonce'  => wp_create_nonce('ntl_claim_' . $claim_id),
        ], home_url('/'));

        $deny_url = add_query_arg([
            'ntl_claim' => (int)$claim_id,
            'action'    => 'deny',
            '_wpnonce'  => wp_create_nonce('ntl_claim_' . $claim_id),
        ], home_url('/'));

        $subject = 'NTL Team: New member request';
        $msg = "Hi {$owner->display_name},\n\n"
             . "A player requested to join your team.\n\n"
             . "Approve: {$approve_url}\n"
             . "Deny: {$deny_url}\n\n"
             . "Thanks!";
        wp_mail($owner->user_email, $subject, $msg);
    }

    private function notify_user_claim_status($user_id, $status) {
        $user = get_userdata($user_id);
        if (!$user || empty($user->user_email)) return;
        $subject = 'Your NTL team request was ' . $status;
        $msg = "Hi {$user->display_name},\n\nYour team request was {$status}.\n\nThanks!";
        wp_mail($user->user_email, $subject, $msg);
    }

    public function handle_claim_action_links() {
        if (!isset($_GET['ntl_claim'], $_GET['action'], $_GET['_wpnonce'])) return;

        $claim_id = (int) $_GET['ntl_claim'];
        $action   = sanitize_key($_GET['action']);
        $nonce    = $_GET['_wpnonce'];

        if (!wp_verify_nonce($nonce, 'ntl_claim_' . $claim_id)) return;

        $team_id = (int) get_post_meta($claim_id, 'team_id', true);
        $user_id = (int) get_post_meta($claim_id, 'user_id', true);
        $status  = (string) get_post_meta($claim_id, 'status', true);

        if (!$team_id || !$user_id || $status !== 'pending') return;

        // Require team owner login to approve/deny
        $owner_id = $this->get_team_owner($team_id);
        if ((int) get_current_user_id() !== (int) $owner_id) {
            auth_redirect();
            return;
        }

        if ($action === 'approve') {
            $this->add_member_to_team($user_id, $team_id);
            update_post_meta($claim_id, 'status', 'approved');
            $this->notify_user_claim_status($user_id, 'approved');
            wp_safe_redirect(add_query_arg('claim', 'approved', get_permalink($team_id)));
            exit;
        }

        if ($action === 'deny') {
            update_post_meta($claim_id, 'status', 'denied');
            $this->notify_user_claim_status($user_id, 'denied');
            wp_safe_redirect(add_query_arg('claim', 'denied', get_permalink($team_id)));
            exit;
        }
    }

    /* ========= Invitations: email-based ========= */

    private function notify_user_team_invite($user_id, $team_id) {
        $user = get_userdata($user_id);
        $team = get_post($team_id);
        if (!$user || !$team) return;

        $subject = 'You have been invited to join a trivia team';
        // You can change this if your account page is different
        $account_url = home_url('/account/');

        $msg  = "Hi {$user->display_name},\n\n";
        $msg .= "You’ve been invited to join the team \"{$team->post_title}\".\n\n";
        $msg .= "Log in to your account and go to the “My Team” tab to join this team.\n";
        $msg .= "If you’re already logged in, you can go here:\n{$account_url}\n\n";
        $msg .= "Thanks!";

        wp_mail($user->user_email, $subject, $msg);
    }

    private function notify_email_team_invite($email, $team_id) {
        $email = strtolower(trim((string)$email));
        if ($email === '') return;

        $team = get_post($team_id);
        if (!$team) return;

        $subject = 'You have been invited to join a trivia team';

        $team_code = get_post_meta($team_id, self::META_TEAM_ID, true);
        // Registration page slug - adjust if yours is different
        $registration_url = add_query_arg([
            'team_id' => $team_code,
        ], home_url('/registration/'));

        $msg  = "Hi,\n\n";
        $msg .= "You’ve been invited to join the team \"{$team->post_title}\".\n\n";
        $msg .= "To join, create your account here:\n{$registration_url}\n\n";
        $msg .= "When you sign up using that link with this email address, your team code will be pre-filled and you’ll be added to the team.\n\n";
        $msg .= "Thanks!";

        wp_mail($email, $subject, $msg);
    }

    /* ========= Minimal dashboard: [ntl_my_team] ========= */

   public function shortcode_my_team($atts, $content = '') {
    if (!is_user_logged_in()) return '<p>Please log in to manage your team.</p>';

    $user_id   = get_current_user_id();
    $owned_id  = $this->get_user_owned_team_id($user_id);
    $member_of = $this->get_user_memberships($user_id);
    $user      = get_userdata($user_id);
    $email     = $user ? strtolower(trim($user->user_email)) : '';

    // === NEW: notice handling via ?ntl=... query var ===
    $notice_code    = isset($_GET['ntl']) ? sanitize_key($_GET['ntl']) : '';
    $notice_message = '';
    $notice_type    = 'info'; // info|success|error

    switch ($notice_code) {
        case 'team_created':
            $notice_message = 'Your team has been created.';
            $notice_type    = 'success';
            break;
        case 'left_team':
            $notice_message = 'You have left the team.';
            $notice_type    = 'success';
            break;
        case 'joined':
            $notice_message = 'You have joined the team.';
            $notice_type    = 'success';
            break;
        case 'claim_pending':
            $notice_message = 'Your request to join this team is pending approval from the captain.';
            $notice_type    = 'info';
            break;
        case 'code_invalid':
            $notice_message = 'We couldn’t find a team with that Team ID. Please double-check and try again.';
            $notice_type    = 'error';
            break;
        case 'owner_transferred':
            $notice_message = 'Team ownership has been transferred.';
            $notice_type    = 'success';
            break;
        case 'invite_sent':
            $notice_message = 'Invite sent. If that email exists in our system, they’ll see it on their dashboard; otherwise they’ll get a registration link.';
            $notice_type    = 'success';
            break;
        case 'invite_accepted':
            $notice_message = 'You’ve joined that team.';
            $notice_type    = 'success';
            break;
        default:
            // no notice
            break;
    }

    // Allow customization via filter if you ever want to tweak copy in theme/plugin.
    if ($notice_message) {
        $notice_message = apply_filters('ntl_team_notice_message', $notice_message, $notice_code, $notice_type);
    }

    // Figure out which teams have invited this user by email (but they’re not yet members)
    $invited_teams = [];
    if ($email !== '') {
        $teams = get_posts([
            'post_type'      => self::TEAM_CPT,
            'post_status'    => ['publish','draft','pending'],
            'numberposts'    => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);

        $member_of_set = array_map('intval', $member_of);

        foreach ($teams as $tid) {
            $tid = (int)$tid;
            if (in_array($tid, $member_of_set, true)) {
                continue; // already a member
            }
            $emails = $this->get_team_emails($tid);
            if (in_array($email, $emails, true)) {
                $invited_teams[] = $tid;
            }
        }
    }

    ob_start(); ?>
    <div class="ntl-my-team">

        <?php if ($notice_message): ?>
            <div class="ntl-notice ntl-notice--<?php echo esc_attr($notice_type); ?>">
                <?php echo esc_html($notice_message); ?>
            </div>
        <?php endif; ?>

        <h3>My Team</h3>

        <?php if ($owned_id): ?>
            <p><strong>Team I Own:</strong>
                <a href="<?php echo esc_url(get_permalink($owned_id)); ?>">
                    <?php echo esc_html(get_the_title($owned_id)); ?>
                </a>
                (Team ID: <?php echo esc_html(get_post_meta($owned_id, self::META_TEAM_ID, true)); ?>)
            </p>

            <form method="post" style="margin:.5rem 0;">
                <?php wp_nonce_field('ntl_transfer_owner', 'ntl_nonce'); ?>
                <input type="hidden" name="ntl_action" value="transfer_owner">
                <input type="hidden" name="team_id" value="<?php echo (int)$owned_id; ?>">
                <label>Transfer Ownership to User ID:
                    <input type="number" name="new_owner_user_id" min="1" required>
                </label>
                <button type="submit">Transfer Ownership</button>
            </form>

            <h4>Invite Players by Email</h4>
            <form method="post" style="margin:.5rem 0;">
                <?php wp_nonce_field('ntl_invite_member', 'ntl_nonce'); ?>
                <input type="hidden" name="ntl_action" value="invite_member">
                <input type="hidden" name="team_id" value="<?php echo (int)$owned_id; ?>">
                <label>Email address:
                    <input type="email" name="invite_email" required>
                </label>
                <button type="submit">Send Invite</button>
            </form>
        <?php else: ?>
            <p><strong>You don’t own a team.</strong></p>
            <form method="post" style="margin:.5rem 0;">
                <?php wp_nonce_field('ntl_create_team', 'ntl_nonce'); ?>
                <input type="hidden" name="ntl_action" value="create_team">
                <label>Team Name (optional):
                    <input type="text" name="team_name" maxlength="120">
                </label>
                <button type="submit">Create New Team</button>
            </form>
        <?php endif; ?>

        <?php if (!empty($invited_teams)): ?>
            <hr>
            <h4>Team Invitations</h4>
            <ul>
                <?php foreach ($invited_teams as $tid): ?>
                    <li>
                        <?php
                            $code = get_post_meta($tid, self::META_TEAM_ID, true);
                            echo esc_html(get_the_title($tid));
                            if ($code) {
                                echo ' (Team ID: ' . esc_html($code) . ')';
                            }
                        ?>
                        <form method="post" style="display:inline;margin-left:.5rem;">
                            <?php wp_nonce_field('ntl_accept_invite', 'ntl_nonce'); ?>
                            <input type="hidden" name="ntl_action" value="accept_invite">
                            <input type="hidden" name="team_id" value="<?php echo (int)$tid; ?>">
                            <button type="submit">Join Team</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <hr>

        <h4>Teams I’m In</h4>
        <?php
        $member_of = array_values(array_unique(array_map('intval', $member_of)));
        if ($member_of):
            echo '<ul>';
            foreach ($member_of as $tid) {
                if (get_post_type($tid) !== self::TEAM_CPT) continue;
                echo '<li><a href="'.esc_url(get_permalink($tid)).'">'.esc_html(get_the_title($tid)).'</a>';
                if ($tid !== $owned_id) {
                    echo ' <form method="post" style="display:inline;margin-left:.5rem;">';
                    wp_nonce_field('ntl_leave_team', 'ntl_nonce');
                    echo '<input type="hidden" name="ntl_action" value="leave_team">';
                    echo '<input type="hidden" name="team_id" value="'.(int)$tid.'">';
                    echo '<button type="submit">Leave</button>';
                    echo '</form>';
                } else {
                    echo ' (Owner)';
                }
                echo '</li>';
            }
            echo '</ul>';
        else:
            echo '<p>None yet.</p>';
        endif;
        ?>

        <hr>

        <h4>Claim or Join a Team</h4>
        <form method="post">
            <?php wp_nonce_field('ntl_claim_team', 'ntl_nonce'); ?>
            <input type="hidden" name="ntl_action" value="claim_team">
            <label>Team ID:
                <input type="text" name="team_id" maxlength="10" required>
            </label>
            <button type="submit">Submit</button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}


    public function handle_dashboard_posts() {
        if (!isset($_POST['ntl_action'], $_POST['ntl_nonce'])) return;
        if (!is_user_logged_in()) return;

        $action  = sanitize_key($_POST['ntl_action']);
        $user_id = get_current_user_id();

        // Invite a player by email (captain-only)
        if ($action === 'invite_member') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_invite_member')) return;

            $team_id      = isset($_POST['team_id']) ? (int) $_POST['team_id'] : 0;
            $invite_email = isset($_POST['invite_email']) ? sanitize_email($_POST['invite_email']) : '';

            if ($team_id && $invite_email && $this->get_team_owner($team_id) === $user_id) {
                $invite_email = strtolower($invite_email);

                // Add to allowed / invited emails if not already present
                $emails = $this->get_team_emails($team_id);
                if (!in_array($invite_email, $emails, true)) {
                    $emails[] = $invite_email;
                    $this->set_team_emails($team_id, $emails);
                }

                // Existing user?
                $existing_user = get_user_by('email', $invite_email);
                if ($existing_user) {
                    $this->notify_user_team_invite($existing_user->ID, $team_id);
                } else {
                    $this->notify_email_team_invite($invite_email, $team_id);
                }
            }

            wp_safe_redirect(add_query_arg('ntl', 'invite_sent', wp_get_referer() ?: home_url('/')));
            exit;
        }

        // Accept invitation from My Team tab
        if ($action === 'accept_invite') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_accept_invite')) return;

            $team_id = isset($_POST['team_id']) ? (int) $_POST['team_id'] : 0;
            $user    = get_userdata($user_id);
            $email   = $user ? strtolower(trim($user->user_email)) : '';

            if ($team_id && $email) {
                $emails = $this->get_team_emails($team_id);
                if (in_array($email, $emails, true)) {
                    $this->add_member_to_team($user_id, $team_id);
                }
            }

            wp_safe_redirect(add_query_arg('ntl', 'invite_accepted', wp_get_referer() ?: home_url('/')));
            exit;
        }

        if ($action === 'create_team') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_create_team')) return;
            $name = isset($_POST['team_name']) ? sanitize_text_field($_POST['team_name']) : '';
            if (!$this->get_user_owned_team_id($user_id)) {
                $this->create_team_for_user($user_id, $name);
            }
            wp_safe_redirect(add_query_arg('ntl', 'team_created', wp_get_referer() ?: home_url('/'))); exit;
        }

        if ($action === 'leave_team') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_leave_team')) return;
            $team_id = isset($_POST['team_id']) ? (int) $_POST['team_id'] : 0;
            if ($team_id && $team_id !== $this->get_user_owned_team_id($user_id)) {
                $this->remove_member_from_team($user_id, $team_id);
            }
            wp_safe_redirect(add_query_arg('ntl', 'left_team', wp_get_referer() ?: home_url('/'))); exit;
        }

        if ($action === 'claim_team') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_claim_team')) return;
            $code    = isset($_POST['team_id']) ? sanitize_text_field($_POST['team_id']) : '';
            $team_id = $this->find_team_by_code($code);

            $user  = get_userdata($user_id);
            $email = $user ? strtolower(trim($user->user_email)) : '';

            if ($team_id) {
                if ($this->email_matches_team($team_id, $email)) {
                    $this->add_member_to_team($user_id, $team_id);
                    wp_safe_redirect(add_query_arg('ntl', 'joined', wp_get_referer() ?: home_url('/'))); exit;
                }
                $claim_id = $this->create_claim($user_id, $team_id);
                if ($claim_id) $this->notify_owner_of_claim($team_id, $claim_id);
                wp_safe_redirect(add_query_arg('ntl', 'claim_pending', wp_get_referer() ?: home_url('/'))); exit;
            }

            wp_safe_redirect(add_query_arg('ntl', 'code_invalid', wp_get_referer() ?: home_url('/'))); exit;
        }

        if ($action === 'transfer_owner') {
            if (!wp_verify_nonce($_POST['ntl_nonce'], 'ntl_transfer_owner')) return;
            $team_id   = isset($_POST['team_id']) ? (int) $_POST['team_id'] : 0;
            $new_owner = isset($_POST['new_owner_user_id']) ? (int) $_POST['new_owner_user_id'] : 0;

            if ($team_id && $new_owner && $this->get_team_owner($team_id) === $user_id) {
                // Enforce single ownership globally
                if (!$this->get_user_owned_team_id($new_owner)) {
                    $this->set_user_owned_team_id($user_id, 0);
                    $this->set_user_owned_team_id($new_owner, $team_id);
                    $this->set_team_owner($team_id, $new_owner);

                    // Ensure both are in member list
                    $this->add_member_to_team($new_owner, $team_id);
                    $this->add_member_to_team($user_id, $team_id);
                }
            }
            wp_safe_redirect(add_query_arg('ntl', 'owner_transferred', wp_get_referer() ?: home_url('/'))); exit;
        }
    }
}

new NTL_Teams_ACF_Aware();

/* =========================
 * WP User Frontend Account Tab integration
 * ========================= */

/**
 * Force WPUF account tabs to:
 * - Dashboard
 * - Edit Profile
 * - My Team
 */
add_filter('wpuf_account_sections', function ($sections) {

    // Normalize to associative array keyed by slug
    $normalized = [];

    if (is_array($sections)) {
        foreach ($sections as $key => $section) {
            if (is_array($section) && isset($section['slug'])) {
                $normalized[$section['slug']] = $section;
            }
        }
    }

    $clean = [];

    // Dashboard
    if (isset($normalized['dashboard'])) {
        $clean['dashboard'] = $normalized['dashboard'];
    } else {
        $clean['dashboard'] = [
            'slug'  => 'dashboard',
            'label' => __('Dashboard', 'wpuf'),
        ];
    }

    // Edit Profile (or Profile)
    if (isset($normalized['edit-profile'])) {
        $clean['edit-profile'] = $normalized['edit-profile'];
    } elseif (isset($normalized['profile'])) {
        $clean['profile'] = $normalized['profile'];
    } else {
        $clean['edit-profile'] = [
            'slug'  => 'edit-profile',
            'label' => __('Edit Profile', 'wpuf'),
        ];
    }

    // My Team
    $clean['ntl-my-team'] = [
        'slug'  => 'ntl-my-team',
        'label' => __('My Team', 'ntl-teams'),
    ];

    return $clean;
}, 50);

/**
 * Render "My Team" tab content.
 */
add_action('wpuf_account_content_ntl-my-team', function ($sections = [], $current_section = '') {

    // Debug marker so we can see if this hook is firing in the HTML source.
    echo '<!-- NTL My Team tab content hook fired -->';

    if (!is_user_logged_in()) {
        echo '<p>Please log in to manage your team.</p>';
        return;
    }

    echo do_shortcode('[ntl_my_team]');
}, 10, 2);

   


/* =========================
 * AJAX: Team lookup for registration (auto-fill team_name)
 * ========================= */

add_action('wp_ajax_ntl_lookup_team', 'ntl_lookup_team_ajax');
add_action('wp_ajax_nopriv_ntl_lookup_team', 'ntl_lookup_team_ajax');

function ntl_lookup_team_ajax() {
    try {
        check_ajax_referer('ntl_team_lookup', 'nonce');

        $code = isset($_POST['team_id']) ? sanitize_text_field(wp_unslash($_POST['team_id'])) : '';
        $code = trim($code);

        if ($code === '') {
            wp_send_json_error(['message' => 'Empty team id']);
        }

        $teams = get_posts([
            'post_type'      => 'ntl_team',
            'post_status'    => 'any',
            'meta_key'       => 'team_id',
            'meta_value'     => $code,
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
        ]);

        if (empty($teams)) {
            wp_send_json_error(['message' => 'No team found for that id']);
        }

        $team_post_id = (int) $teams[0];
        $team_name    = get_the_title($team_post_id);

        wp_send_json_success([
            'team_id'   => $team_post_id,
            'team_name' => $team_name,
        ]);
    } catch (Throwable $e) {
        wp_send_json_error(['message' => $e->getMessage()]);
    }
}

/* =========================
 * Front-end JS: auto-fill team_name after team_id blur/change
 * and use ?team_id= param on registration URL
 * ========================= */

add_action('wp_enqueue_scripts', function () {
    wp_register_script(
        'ntl-team-reg',
        plugins_url('assets/js/ntl-team-reg.js', __FILE__),
        ['jquery'],
        '1.1.0',
        true
    );

    wp_localize_script('ntl-team-reg', 'NTLTeamReg', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('ntl_team_lookup'),
    ]);

    wp_enqueue_script('ntl-team-reg');
});


add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style(
        'ntl-teams-styles',
        plugins_url('assets/css/ntl-teams.css', __FILE__),
        [],
        '1.0.0'
    );
});

add_filter( 'gettext', function( $translated, $original, $domain ) {
    // WPUF (or WooCommerce) “From your account dashboard…” line
    if (
        strpos( $original, 'From your account dashboard you can view your' ) !== false
    ) {
        return ''; // completely hide it
    }

    return $translated;
}, 20, 3 );
