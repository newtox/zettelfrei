<?php

namespace App\Support;

use App\Models\Room;

class RoomTemplates
{
    public const ALL = [
        'trees' => [
            'label' => 'Weihnachtsbäume',
            'hint' => 'Rundgang von Baum zu Baum, Punkte pro Kriterium',
            'items_hint' => 'Die Bäume, die ihr bewertet. Benennt sie z. B. nach denen, die dort wohnen.',
            'placeholder' => 'z. B. Erika & Jörg',
            'name' => 'Baumbewertung',
            'mode' => Room::SCORE,
            'item_label' => 'Baum',
            'items_label' => 'Bäume',
            'rating_style' => 'lights',
            'exclude_own' => true,
            'own_question' => Room::OWN_QUESTIONS['tree']['question'],
            'own_none_label' => Room::OWN_QUESTIONS['tree']['none'],
            'photos_enabled' => true,
            'photos_own_only' => false,
            'one_at_a_time' => true,
            'max_choices' => 1,
            'theme' => 'christmas',
            'preset' => 'Weihnachtsbaum',
        ],
        'contest' => [
            'label' => 'Wettbewerb',
            'hint' => 'Alle Beiträge gleichzeitig bewerten, z. B. Plätzchen oder Kostüme',
            'items_hint' => 'Die Beiträge, die bewertet werden, z. B. jede Plätzchensorte oder jedes Kostüm.',
            'placeholder' => 'z. B. Zimtsterne',
            'name' => 'Wettbewerb',
            'mode' => Room::SCORE,
            'item_label' => 'Beitrag',
            'items_label' => 'Beiträge',
            'rating_style' => 'stars',
            'exclude_own' => true,
            'own_question' => Room::OWN_QUESTIONS['entry']['question'],
            'own_none_label' => Room::OWN_QUESTIONS['entry']['none'],
            'photos_enabled' => true,
            'photos_own_only' => false,
            'one_at_a_time' => false,
            'max_choices' => 1,
            'theme' => 'dark',
            'preset' => 'Allgemein',
        ],
        'poll' => [
            'label' => 'Umfrage',
            'hint' => 'Alle wählen eine Option, z. B. wohin es zum Essen geht',
            'items_hint' => 'Die Antworten, aus denen alle auswählen.',
            'placeholder' => 'z. B. Pizzeria am Markt',
            'name' => 'Wohin gehen wir?',
            'mode' => Room::CHOICE,
            'item_label' => 'Option',
            'items_label' => 'Optionen',
            'rating_style' => 'lights',
            'exclude_own' => false,
            'own_question' => Room::OWN_QUESTIONS['generic']['question'],
            'own_none_label' => Room::OWN_QUESTIONS['generic']['none'],
            'photos_enabled' => false,
            'photos_own_only' => false,
            'one_at_a_time' => false,
            'max_choices' => 1,
            'theme' => 'light',
            'preset' => null,
        ],
    ];
}
