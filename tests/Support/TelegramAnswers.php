<?php

namespace Tests\Support;

/**
 * Telegram's own answers, with every field it always sends.
 *
 * Nutgram 5 refuses an answer that lacks one of them, so a shortened stand-in fails where the real
 * thing would not. The lists follow the Bot API server's source (JsonUser and JsonChat).
 */
final class TelegramAnswers
{
    /**
     * @param  array<string, mixed>  $bot
     * @return array<string, mixed>
     */
    public static function getMe(array $bot): array
    {
        return $bot + [
            'is_bot' => true, 'first_name' => 'Bot',
            'can_join_groups' => true, 'can_read_all_group_messages' => false,
            'supports_inline_queries' => false, 'needs_inline_query_location' => false,
            'supports_guest_queries' => false, 'can_connect_to_business' => false,
            'has_main_web_app' => false, 'has_topics_enabled' => false, 'has_topic_sidebar' => false,
            'allows_users_to_create_topics' => false, 'can_manage_bots' => false,
            'supports_join_request_queries' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $chat
     * @return array<string, mixed>
     */
    public static function getChat(array $chat): array
    {
        return $chat + [
            'accent_color_id' => 0, 'max_reaction_count' => 11,
            'accepted_gift_types' => [
                'unlimited_gifts' => false, 'limited_gifts' => false, 'unique_gifts' => false,
                'premium_subscription' => false, 'gifts_from_channels' => false,
            ],
        ];
    }
}
