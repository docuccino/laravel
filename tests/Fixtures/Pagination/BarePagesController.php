<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Pagination;

use Docuccino\Laravel\Tests\Fixtures\ApiResources\ArticleResource;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Workbench\App\Models\Form;

/** Endpoints returning a paginator itself, with no resource collection around it. */
final class BarePagesController
{
    /** @return LengthAwarePaginator<int, AuthorData> */
    public function authors(): LengthAwarePaginator
    {
        return Form::query()->paginate(15)->through(static fn (Form $form): AuthorData => new AuthorData($form->name, ''));
    }

    /** @return CursorPaginator<int, AuthorData> */
    public function authorFeed(): CursorPaginator
    {
        return Form::query()->cursorPaginate(15)->through(static fn (Form $form): AuthorData => new AuthorData($form->name, ''));
    }

    /** @return LengthAwarePaginator<int, ArticleResource> */
    public function articles(): LengthAwarePaginator
    {
        return Form::query()->paginate(15)->through(static fn (Form $form): ArticleResource => new ArticleResource($form));
    }

    public function labels(): JsonResponse
    {
        return response()->json(['labels' => Form::query()->paginate(15)->through(static fn (Form $form): array => ['label' => $form->name])]);
    }
}
