<?php

namespace App\Features\Priv8GroupFlags;

use App\Features\Group\Queries\SearchGroups;
use App\Models\Group;
use App\Support\Database\SearchCollation;
use App\Support\SearchInput;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/** priv8: グループの検索・一覧に、一覧に出さないグループ（GroupFlags の unlisted）を出さない。ほかは上流の SearchGroups のまま */
class Priv8SearchGroups extends SearchGroups
{
    /** @return LengthAwarePaginator<int, Group> */
    public function __invoke(string $keyword = '', ?int $categoryId = null, int $perPage = self::PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        $keyword = Str::trim($keyword);
        SearchInput::ensureTerm($keyword);
        $unlisted = GroupFlags::unlistedIds();

        return Group::query()
            ->when($unlisted !== [], fn ($q) => $q->whereNotIn('id', $unlisted))
            ->when($keyword !== '', fn ($q) => SearchCollation::whereContains($q, 'name', $keyword))
            ->when($categoryId !== null, fn ($q) => $q->where('group_category_id', $categoryId))
            ->with(['category', 'image'])
            ->withCount('members')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, page: $page)
            ->withQueryString();
    }
}
