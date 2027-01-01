<?php

declare(strict_types=1);

namespace App\Database;

/** priv8: 足した機能の表の、時刻の列（表の中は UTC）。上流の {@see InstantColumns} に混ぜる。列を足したらここにも足す */
final class Priv8InstantColumns
{
    /** @var array<string, list<string>> */
    public const TABLES = [
        'priv8_audit_logs' => ['created_at'],
        'priv8_discord_accounts' => ['last_login_at', 'created_at', 'updated_at'],
        'priv8_doc_revisions' => ['edited_at', 'created_at'],
        'priv8_docs' => ['last_edited_at', 'created_at', 'updated_at', 'deleted_at'],
        'priv8_flow_announcement_mail_offs' => ['created_at'],
        'priv8_flow_announcement_reads' => ['read_at'],
        'priv8_flow_announcements' => ['created_at', 'updated_at'],
        'priv8_flow_categories' => ['created_at', 'updated_at'],
        'priv8_flow_channels' => ['created_at', 'updated_at'],
        'priv8_flow_rotas' => ['created_at', 'updated_at'],
        'priv8_flow_shift_reminders' => ['occurrence_start', 'created_at'],
        'priv8_flow_shift_signups' => ['occurrence_start', 'created_at', 'updated_at'],
        'priv8_flow_silenced' => ['created_at', 'updated_at'],
        'priv8_flow_slot_overrides' => ['occurrence_start', 'starts_at', 'ends_at', 'created_at', 'updated_at'],
        'priv8_flow_slot_things' => ['scheduled_at', 'created_at', 'updated_at'],
        'priv8_flow_slot_volumes' => ['scheduled_at', 'starts_at', 'ends_at', 'created_at', 'updated_at'],
        'priv8_flow_slots' => ['starts_at', 'ends_at', 'created_at', 'updated_at', 'kept_until'],
        'priv8_form_responses' => ['created_at', 'updated_at'],
        'priv8_forms' => ['closes_at', 'created_at', 'updated_at', 'published_notified_at', 'reminded_at', 'responses_notified_at', 'closed_at'],
        'priv8_group_flags' => ['created_at', 'updated_at'],
        'priv8_group_former_names' => ['created_at'],
        'priv8_group_icons' => ['created_at', 'updated_at'],
        'priv8_group_operations' => ['created_at'],
        'priv8_house_drafts' => ['created_at'],
        'priv8_house_members' => ['seen_at', 'created_at', 'updated_at'],
        'priv8_kit_refs' => ['written_at'],
        'priv8_looks' => ['worn_at', 'created_at', 'updated_at'],
        'priv8_manager_asks' => ['created_at', 'updated_at'],
        'priv8_manager_reads' => ['taken_at', 'created_at', 'updated_at'],
        'priv8_map_changes' => ['created_at'],
        'priv8_map_features' => ['created_at', 'updated_at'],
        'priv8_map_group_pins' => ['created_at', 'updated_at'],
        'priv8_map_layers' => ['created_at', 'updated_at'],
        'priv8_map_member_pins' => ['created_at', 'updated_at'],
        'priv8_map_note_replies' => ['created_at', 'updated_at'],
        'priv8_map_notes' => ['resolved_at', 'created_at', 'updated_at'],
        'priv8_maps' => ['created_at', 'updated_at'],
        'priv8_private_channel_receipts' => ['created_at', 'updated_at'],
        'priv8_private_channels' => ['created_at', 'updated_at'],
        'priv8_secret_rooms' => ['created_at', 'updated_at'],
        'priv8_site_values' => ['created_at', 'updated_at'],
        'priv8_talk_choices' => ['answered_at', 'created_at', 'updated_at'],
        'priv8_ticket_events' => ['starts_at', 'ends_at', 'created_at', 'updated_at', 'opened_at'],
        'priv8_ticket_orders' => ['charge_attempted_at', 'paid_at', 'refunded_at', 'created_at', 'updated_at'],
        'priv8_ticket_transfers' => ['responded_at', 'created_at', 'updated_at'],
        'priv8_ticket_types' => ['sales_starts_at', 'sales_ends_at', 'created_at', 'updated_at'],
        'priv8_tickets' => ['checked_in_at', 'created_at', 'updated_at'],
        'priv8_wiki_files' => ['created_at', 'updated_at'],
        'priv8_wiki_pages' => ['created_at', 'updated_at'],
        'priv8_wiki_revisions' => ['created_at'],
        'priv8_wiki_watches' => ['created_at'],
        // ランチランダマイザー（App\Features\Priv8Lunch）
        'site_lunch_days' => ['closes_at', 'drawn_at', 'created_at', 'updated_at'],
        'site_lunch_seats' => ['leaves_at'],
    ];
}
