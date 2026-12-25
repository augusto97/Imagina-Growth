<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Update;

use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Models\ProductFeed;
use RuntimeException;

/** Alguien quitó o cambió el archivo mientras la cola lo leía (0.95.0): lo que llegó ya no se usa. */
final class FeedGone extends RuntimeException
{
    /** Se pregunta justo antes de guardar. Dentro de una transacción, además lo aparta hasta que termine. */
    public static function check(ProductFeed $feed): void
    {
        if (! ProductFeed::query()->withoutGlobalScopes()->whereKey($feed->id)->where('status', $feed->getOriginal('status'))->whereNotNull('task')->lockForUpdate()->exists()) {
            throw new self('El archivo de productos ya no está en uso.');
        }
    }

    /** Lo que alcanzó a guardarse sobra. */
    public static function clean(ProductFeed $feed): void
    {
        if (ProductFeed::query()->withoutGlobalScopes()->whereKey($feed->id)->exists()) {
            FeedStore::drop($feed, FeedStore::WAITING);
            FeedStore::drop($feed, FeedStore::PART);
        } else {
            FeedStore::forget($feed);
        }
    }
}
