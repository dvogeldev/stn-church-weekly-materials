<?php
/**
 * Plugin Name: Church Weekly Materials Manager
 * Description: Correctly handles content dates vs. retention dates for bulletins.
 * Version: 1.5.0
 * Author: Your Name
 * License: GPL-2.0+
 */

// SECURITY
defined( 'ABSPATH' ) || exit;

// ACF field registration
if ( function_exists( 'acf_add_local_field_group' ) ) {
    church_weekly_materials_register_acf_fields();
} else {
    add_action( 'acf/init', 'church_weekly_materials_register_acf_fields' );
}

function church_weekly_materials_register_acf_fields() {
    acf_add_local_field_group( array(
        'key' => 'group_weekly_materials',
        'title' => 'Weekly Materials',
        'fields' => array(
            array(
                'key' => 'field_bulletin_pdf',
                'label' => 'Bulletin PDF',
                'name' => 'bulletin_pdf',
                'type' => 'file',
                'instructions' => 'Upload weekly bulletin PDF (max 1 file)',
                'required' => 1,
                'return_format' => 'url',
                'library' => 'pdf',
            ),
            array(
                'key' => 'field_liturgical_guide_pdf',
                'label' => 'Liturgical Guide PDF',
                'name' => 'liturgical_guide_pdf',
                'type' => 'file',
                'instructions' => 'Upload weekly liturgical guide PDF (max 1 file)',
                'required' => 1,
                'return_format' => 'url',
                'library' => 'pdf',
            ),
            array(
                'key' => 'field_monthly_calendar_pdf',
                'label' => 'Monthly Calendar PDF',
                'name' => 'monthly_calendar_pdf',
                'type' => 'file',
                'instructions' => 'Upload monthly calendar PDF (optional - max 1 file)',
                'required' => 0,
                'return_format' => 'url',
                'library' => 'pdf',
            ),
        ),
        'location' => array(
            array(
                array(
                    'param' => 'post_type',
                    'operator' => '==',
                    'value' => 'weekly_materials',
                ),
            ),
        ),
    ) );
}

class Church_Weekly_Materials {
    public function __construct() {
        add_action( 'init', array( $this, 'register_post_type' ) );
        add_action( 'plugins_loaded', array( $this, 'setup_weekly_cleanup' ) );
        add_action( 'acf/save_post', array( $this, 'process_upload' ), 20 );
        add_filter( 'acf/load_value', array( $this, 'set_content_date' ), 10, 3 );
    }

    public function register_post_type() {
        register_post_type( 'weekly_materials',
            array(
                'labels' => array(
                    'name' => __( 'Weekly Materials', 'church-weekly-materials' ),
                    'singular_name' => __( 'Weekly Material', 'church-weekly-materials' ),
                ),
                'public' => true,
                'show_ui' => true,
                'has_archive' => true,
                'rewrite' => array( 'slug' => 'weekly-materials' ),
                'supports' => array( 'title', 'revisions' ),
                'menu_icon' => 'dashicons-media-document',
            )
        );
    }

    public function setup_weekly_cleanup() {
        if ( ! wp_next_scheduled( 'weekly_materials_cleanup' ) ) {
            wp_schedule_event( time(), 'daily', 'weekly_materials_cleanup' );
        }
        add_action( 'weekly_materials_cleanup', array( $this, 'delete_old_files' ) );
    }

    public function delete_old_files() {
        $days_old = 45;
        $date_threshold = date( 'Y-m-d', strtotime( "-{$days_old} days" ) );

        // CRITICAL CHANGE: Now uses upload date (not content date) for cleanup
        $args = array(
            'post_type' => 'weekly_materials',
            'post_status' => 'publish',
            'date_query' => array(
                array(
                    'before' => $date_threshold,
                    'inclusive' => true,
                )
            ),
            'posts_per_page' => -1,
        );

        $old_posts = get_posts( $args );

        foreach ( $old_posts as $post ) {
            $this->delete_pdf_file( get_field( 'bulletin_pdf', $post->ID ) );
            $this->delete_pdf_file( get_field( 'liturgical_guide_pdf', $post->ID ) );
            $this->delete_pdf_file( get_field( 'monthly_calendar_pdf', $post->ID ) );
            wp_delete_post( $post->ID, true );
        }
    }

    private function delete_pdf_file( $file_url ) {
        if ( ! $file_url ) return;

        $file_path = str_replace( site_url(), ABSPATH, $file_url );
        $file_path = str_replace( '\\', '/', $file_path );

        if ( file_exists( $file_path ) ) {
            unlink( $file_path );
            $this->log( "Deleted: {$file_path}" );
        } else {
            $this->log( "File not found: {$file_path}" );
        }

        $attachment_id = attachment_url_to_postid( $file_url );
        if ( $attachment_id ) {
            wp_delete_attachment( $attachment_id, true );
            $this->log( "Media entry deleted: {$attachment_id}" );
        }
    }

    private function log( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( "[Church Weekly Materials] {$message}" );
        }
    }

    /**
     * SET CONTENT DATE (from filename) - for display/sorting
     */
    public function set_content_date( $value, $post_id, $field ) {
        if ( ! $value || get_post_type( $post_id ) !== 'weekly_materials' ) {
            return $value;
        }

        $file_type = $this->get_file_type( $field['name'] );
        $filename = basename( $value );
        $date_info = $this->parse_filename( $filename, $file_type );

        if ( ! $date_info ) return $value;

        // Store content date as post meta (for display)
        if ( in_array( $file_type, [ 'Bulletin', 'Liturgical Guide' ] ) ) {
            update_post_meta( $post_id, '_content_date', $date_info['date'] );
        } elseif ( $file_type === 'Monthly Calendar' ) {
            update_post_meta( $post_id, '_content_date', $date_info['month'] . ' ' . $date_info['year'] );
        }

        return $value;
    }

    /**
     * PROCESS UPLOAD (sets metadata and attachment dates)
     */
    public function process_upload( $post_id ) {
        if ( get_post_type( $post_id ) !== 'weekly_materials' ) return;

        $pdf_fields = [
            'bulletin_pdf' => 'Bulletin',
            'liturgical_guide_pdf' => 'Liturgical Guide',
            'monthly_calendar_pdf' => 'Monthly Calendar'
        ];

        foreach ( $pdf_fields as $field_key => $file_type ) {
            $file_url = get_field( $field_key, $post_id );
            if ( ! $file_url ) continue;

            $attachment_id = attachment_url_to_postid( $file_url );
            if ( ! $attachment_id ) continue;

            $filename = basename( $file_url );
            $date_info = $this->parse_filename( $filename, $file_type );
            if ( ! $date_info ) continue;

            // Set attachment date to content date (for display)
            $this->set_attachment_date( $attachment_id, $date_info, $file_type );

            // Generate and set caption/description
            $this->set_media_metadata( $attachment_id, $file_type, $date_info );
        }
    }

    private function set_attachment_date( $attachment_id, $date_info, $file_type ) {
        $current_date = get_post_field( 'post_date', $attachment_id );
        if ( ! empty( $current_date ) && $current_date != '0000-00-00 00:00:00' ) {
            return;
        }

        $wp_date = '';
        if ( in_array( $file_type, [ 'Bulletin', 'Liturgical Guide' ] ) ) {
            $date_obj = DateTime::createFromFormat( 'F j, Y', $date_info['date'] );
            if ( $date_obj ) {
                $wp_date = $date_obj->format( 'Y-m-d H:i:s' );
            }
        } 
        elseif ( $file_type === 'Monthly Calendar' ) {
            $date_obj = DateTime::createFromFormat( 'F Y', $date_info['month'] . ' ' . $date_info['year'] );
            if ( $date_obj ) {
                $date_obj->setDate( $date_info['year'], $date_obj->format( 'n' ), 1 );
                $wp_date = $date_obj->format( 'Y-m-d H:i:s' );
            }
        }

        if ( $wp_date ) {
            wp_update_post( [
                'ID' => $attachment_id,
                'post_date' => $wp_date,
                'post_date_gmt' => get_gmt_from_date( $wp_date )
            ] );
            $this->log( "Set attachment date for {$attachment_id}: {$wp_date}" );
        }
    }

    private function set_media_metadata( $attachment_id, $file_type, $date_info ) {
        $caption = $this->generate_caption( $file_type, $date_info );
        $description = $this->generate_description( $file_type, $date_info );

        $current_caption = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
        $current_description = get_post_field( 'post_content', $attachment_id );

        if ( empty( $current_caption ) ) {
            wp_update_post( [
                'ID' => $attachment_id,
                'post_title' => $caption
            ] );
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $caption );
        }

        if ( empty( $current_description ) ) {
            wp_update_post( [
                'ID' => $attachment_id,
                'post_content' => $description
            ] );
        }
    }

    private function get_file_type( $field_name ) {
        $file_type = str_replace( '_pdf', '', $field_name );
        $file_type = str_replace( '_', ' ', $file_type );
        return ucwords( $file_type );
    }

    private function parse_filename( $filename, $file_type ) {
        // Bulletin & Liturgical: 072625.pdf (MMDDYY)
        if ( in_array( $file_type, ['Bulletin', 'Liturgical Guide'] ) ) {
            if ( preg_match( '/(\d{2})(\d{2})(\d{2})\./', $filename, $matches ) ) {
                $month = $matches[1];
                $day = $matches[2];
                $year = '20' . $matches[3];
                return [
                    'date' => date( 'F j, Y', strtotime( "{$year}-{$month}-{$day}" ) ),
                    'season' => $this->get_liturgical_season( $month, $day, $year )
                ];
            }
        }

        // Monthly Calendar: 07-July-2025.pdf
        if ( $file_type === 'Monthly Calendar' ) {
            if ( preg_match( '/(\d{2})-(\w+)-(\d{4})\./', $filename, $matches ) ) {
                $month = $matches[1];
                $month_name = ucfirst( strtolower( $matches[2] ) );
                $year = $matches[3];
                return [
                    'month' => $month_name,
                    'year' => $year
                ];
            }
        }

        return false;
    }

    private function get_liturgical_season( $month, $day, $year ) {
        $date = new DateTime( "{$year}-{$month}-{$day}" );
        $timestamp = $date->getTimestamp();
        
        $advent_start = strtotime( '24 November ' . $year );
        $christmas_start = strtotime( '25 December ' . $year );
        $epiphany = strtotime( '6 January ' . ($year+1) );
        $lent_start = strtotime( 'Ash Wednesday', $date->setDate( $year, 3, 1 )->getTimestamp() );
        $easter = strtotime( 'Easter Sunday', $date->setDate( $year, 1, 1 )->getTimestamp() );
        $pentecost = strtotime( '+49 days', $easter );
        
        if ( $timestamp >= $advent_start && $timestamp < $christmas_start ) {
            return 'Advent';
        }
        if ( $timestamp >= $christmas_start && $timestamp < $epiphany ) {
            return 'Christmas Season';
        }
        if ( $timestamp >= $lent_start && $timestamp < $easter ) {
            return 'Lent';
        }
        if ( $timestamp >= $easter && $timestamp < $pentecost ) {
            return 'Easter Season';
        }
        return 'Ordinary Time';
    }

    private function generate_caption( $file_type, $date_info ) {
        if ( $file_type === 'Bulletin' ) {
            return "Weekly Bulletin – {$date_info['date']}";
        }
        if ( $file_type === 'Liturgical Guide' ) {
            return "Liturgical Guide – {$date_info['date']}";
        }
        if ( $file_type === 'Monthly Calendar' ) {
            return "Monthly Parish Calendar – {$date_info['month']} {$date_info['year']}";
        }
        return '';
    }

    private function generate_description( $file_type, $date_info ) {
        if ( $file_type === 'Bulletin' ) {
            return "This week’s church bulletin includes the liturgical calendar, upcoming events, parish announcements, prayer requests, and reflections for Sunday Mass. Please join us in worship this weekend as we continue our journey through {$date_info['season']}. For more information, visit our website or contact the parish office.";
        }
        if ( $file_type === 'Liturgical Guide' ) {
            return "The official Liturgical Guide for Sunday, {$date_info['date']}, provides detailed readings, prayers, and homily suggestions for the 18th Sunday in {$date_info['season']}. This resource is designed for clergy, lectors, and those preparing for worship. It aligns with the Roman Missal and current liturgical norms.";
        }
        if ( $file_type === 'Monthly Calendar' ) {
            return "A comprehensive overview of all parish events, Mass schedules, sacraments, meetings, and special celebrations for the month of {$date_info['month']} {$date_info['year']}. Download this calendar to stay informed about community activities and spiritual opportunities throughout the month.";
        }
        return '';
    }
}

new Church_Weekly_Materials();