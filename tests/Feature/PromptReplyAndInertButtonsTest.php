<?php

namespace Tests\Feature;

use App\Bot\Kernel\PromptReply;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\TestCase;

/**
 * Bot API 10.3 on two everyday surfaces: a wizard question opens the reply field by itself
 * (`force_reply` on an inline keyboard), and a label-only button is disabled on the phone instead of
 * round-tripping a `noop` callback.
 */
class PromptReplyAndInertButtonsTest extends TestCase
{
    private function question(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
            InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'),
        );
    }

    public function test_a_wizard_question_sent_as_a_new_message_opens_the_reply_field(): void
    {
        $out = PromptReply::normalizeRequest(['json' => ['chat_id' => 4242, 'text' => 'قیمت را بفرستید:', 'reply_markup' => $this->question()]], 'sendMessage');

        $this->assertTrue($out['json']['reply_markup']->force_reply);
        $this->assertCount(2, $out['json']['reply_markup']->inline_keyboard[0], 'the controls stay');
    }

    public function test_the_array_and_multipart_shapes_get_it_too(): void
    {
        $markup = ['inline_keyboard' => [[['text' => '❌ لغو', 'callback_data' => 'cancel']]]];

        $json = PromptReply::normalizeRequest(['json' => ['chat_id' => 4242, 'text' => 'x', 'reply_markup' => $markup]], 'sendMessage');
        $this->assertTrue($json['json']['reply_markup']['force_reply']);

        $multipart = PromptReply::normalizeRequest(['multipart' => [
            ['name' => 'chat_id', 'contents' => '4242'],
            ['name' => 'text', 'contents' => 'x'],
            ['name' => 'reply_markup', 'contents' => json_encode($markup)],
        ]], 'sendMessage');
        $sent = collect($multipart['multipart'])->firstWhere('name', 'reply_markup')['contents'];
        $this->assertTrue(json_decode($sent, true)['force_reply']);
    }

    /** Telegram refuses to change `force_reply` on an edit — so an edit is never given one. */
    public function test_edits_groups_and_plain_screens_are_left_alone(): void
    {
        $request = ['json' => ['chat_id' => 4242, 'message_id' => 7, 'text' => 'x', 'reply_markup' => $this->question()]];
        $this->assertNull(PromptReply::normalizeRequest($request, 'editMessageText')['json']['reply_markup']->force_reply);

        $group = ['json' => ['chat_id' => -100777, 'text' => 'x', 'reply_markup' => $this->question()]];
        $this->assertNull(PromptReply::normalizeRequest($group, 'sendMessage')['json']['reply_markup']->force_reply, 'not in a group');

        $menu = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🛒 خرید', callback_data: 'menu:buy'));
        $screen = ['json' => ['chat_id' => 4242, 'text' => 'x', 'reply_markup' => $menu]];
        $this->assertNull(PromptReply::normalizeRequest($screen, 'sendMessage')['json']['reply_markup']->force_reply, 'a screen is not a question');
    }

    public function test_a_label_button_is_disabled_rather_than_a_noop_callback(): void
    {
        $button = json_decode(json_encode(Ui::inert('─── 📂 دسته ───')), true);

        $this->assertArrayHasKey('disabled', $button);
        $this->assertArrayNotHasKey('callback_data', $button, 'nothing to round-trip');
        $this->assertSame('─── 📂 دسته ───', $button['text']);
    }
}
