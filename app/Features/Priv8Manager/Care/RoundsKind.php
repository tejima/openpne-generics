<?php

namespace App\Features\Priv8Manager\Care;

use App\Admin\Content\ContentKind;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Model;

/** priv8: 管理人が見回る書き込みの種類（ManagerCare） */
enum RoundsKind: string
{
    case Diary = 'diary';
    case DiaryComment = 'diary-comment';
    case TimelinePost = 'timeline-post';
    case Topic = 'topic';
    case TopicComment = 'topic-comment';

    public function label(): string
    {
        return match ($this) {
            self::Diary => '日記',
            self::DiaryComment => '日記のコメント',
            self::TimelinePost => 'タイムライン',
            self::Topic => 'トピック',
            self::TopicComment => 'トピックのコメント',
        };
    }

    public function feature(): Feature
    {
        return match ($this) {
            self::Diary, self::DiaryComment => Feature::Diary,
            self::TimelinePost => Feature::Timeline,
            self::Topic, self::TopicComment => Feature::GroupTopic,
        };
    }

    public function url(Model $post): string
    {
        return match ($this) {
            self::Diary => route('diary.show', $post->getKey()),
            self::DiaryComment => route('diary.show', $post->getAttribute('diary_id')),
            self::TimelinePost => route('timeline.show', $post->getAttribute('in_reply_to_id') ?? $post->getKey()),
            self::Topic => route('group.topics.show', $post->getKey()),
            self::TopicComment => route('group.topics.show', $post->getAttribute('group_topic_id')),
        };
    }

    /** 管理画面の一覧。タイムラインは、書き込みの画面で消せる */
    public function adminUrl(int $id): ?string
    {
        $kind = match ($this) {
            self::Diary => ContentKind::Diaries,
            self::DiaryComment => ContentKind::DiaryComments,
            self::TimelinePost => null,
            self::Topic => ContentKind::Topics,
            self::TopicComment => ContentKind::TopicComments,
        };

        return $kind === null ? null : route('admin.posts', ['kind' => $kind->value]);
    }
}
