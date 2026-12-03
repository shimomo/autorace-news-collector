<?php

declare(strict_types=1);

namespace Shimomo\AutoraceNewsCollector\Sources;

use DateTimeImmutable;
use DateTimeZone;
use Shimomo\AutoraceNewsCollector\Article;
use Shimomo\AutoraceNewsCollector\Contracts\Source as SourceContract;
use Shimomo\AutoraceNewsCollector\Feed\XmlDocument;
use Shimomo\AutoraceNewsCollector\FetchResult;
use Shimomo\AutoraceNewsCollector\Html\BodyNormalizer;
use Shimomo\AutoraceNewsCollector\Http\HttpFetcher;
use Shimomo\AutoraceNewsCollector\SourceFailure;

/**
 * WordPress の RSS 2.0（/feed/）で記事を取る。REST API をログイン必須にしたサイト用（川口・伊勢崎）。
 *
 * REST が `rest_login_required`（HTTP 401）を返すようになってもフィードは開いている。
 * 記事 ID は guid の `p=` で、REST の投稿 ID と同じ番号なので、REST で保存した記事と二重にならない。
 * REST と比べた違いは3つ: 最新の件数（既定10件）だけでページ送りが無い、アイキャッチが無い（本文先頭の画像で代える）、
 * category には投稿の分類とタグしか出ない（川口 news の独自の分類は落ちる）。
 *
 * @author shimomo
 */
final class WordPressFeedSource implements SourceContract
{
    /**
     * @param \Shimomo\AutoraceNewsCollector\Sources\WordPressSite $site
     * @param \Shimomo\AutoraceNewsCollector\Http\HttpFetcher $fetcher
     * @param \Shimomo\AutoraceNewsCollector\Html\BodyNormalizer $normalizer
     */
    public function __construct(
        private WordPressSite $site,
        private HttpFetcher $fetcher,
        private BodyNormalizer $normalizer = new BodyNormalizer(),
    ) {
    }

    /**
     * @return string
     */
    #[\Override]
    public function key(): string
    {
        return $this->site->key;
    }

    /**
     * @return string
     */
    #[\Override]
    public function name(): string
    {
        return $this->site->name;
    }

    /**
     * @param ?\DateTimeImmutable $since
     * @return \Shimomo\AutoraceNewsCollector\FetchResult
     */
    #[\Override]
    public function fetch(?DateTimeImmutable $since): FetchResult
    {
        $document = XmlDocument::fromString($this->fetcher->get($this->site->feedUrl())->body);
        $timezone = new DateTimeZone('Asia/Tokyo');
        $articles = [];
        $failures = [];

        foreach ($document->elements('/rss/channel/item') as $item) {
            $link = $document->text('link', $item);
            $rawTitle = $document->text('title', $item);
            $guid = $document->text('guid', $item);
            $pubDate = $document->text('pubDate', $item);

            if ($link === null || $link === '' || $rawTitle === null || $guid === null || $pubDate === null) {
                $failures[] = new SourceFailure($this->key(), $link, 'Feed item is missing link, title, guid, or pubDate.');

                continue;
            }

            // guid は `https://example.jp/?p=123`（独自の投稿タイプは `?post_type=news&p=123`）。
            // ホストは移転前のもの（http や別ドメイン）が残ることがあるので、番号だけを見る
            if (preg_match('~[?&]p=(\d+)(?:&|$)~', $guid, $matches) !== 1) {
                $failures[] = new SourceFailure($this->key(), $link, sprintf('Could not derive the post id from the guid "%s".', $guid));

                continue;
            }

            $publishedAt = DateTimeImmutable::createFromFormat('!' . DATE_RSS, $pubDate);

            if ($publishedAt === false) {
                $failures[] = new SourceFailure($this->key(), $link, sprintf('Unparseable pubDate "%s".', $pubDate));

                continue;
            }

            // REST の title.rendered と同じく、実体参照とタグを含み得る
            $title = trim(html_entity_decode(strip_tags($rawTitle), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($title === '') {
                $failures[] = new SourceFailure($this->key(), $link, 'Feed item title is empty.');

                continue;
            }

            $publishedAt = $publishedAt->setTimezone($timezone);

            if ($since !== null && $publishedAt < $since) {
                continue;
            }

            $body = $this->normalizer->normalize($document->text('content:encoded', $item) ?? '', $link);
            $summary = BodyNormalizer::toText($document->text('description', $item) ?? '');

            $articles[] = new Article(
                $this->key(),
                $this->name(),
                $matches[1],
                $link,
                $title,
                [...$this->site->fixedCategories, ...array_values(array_filter(
                    $document->texts('category', $item),
                    static fn(string $category): bool => $category !== '',
                ))],
                $publishedAt,
                $summary === '' ? null : $summary,
                $body->html,
                $body->text,
                $body->thumbnailUrl,
            );
        }

        return new FetchResult($articles, $failures);
    }
}
