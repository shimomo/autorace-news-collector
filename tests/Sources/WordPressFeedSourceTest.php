<?php

declare(strict_types=1);

namespace Shimomo\AutoraceNewsCollector\Tests\Sources;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shimomo\AutoraceNewsCollector\Http\HttpException;
use Shimomo\AutoraceNewsCollector\Http\HttpFetcher;
use Shimomo\AutoraceNewsCollector\Sources\WordPressFeedSource;
use Shimomo\AutoraceNewsCollector\Sources\WordPressSite;
use Shimomo\AutoraceNewsCollector\Tests\Support\Fixtures;
use Shimomo\AutoraceNewsCollector\Tests\Support\SpySleeper;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author shimomo
 */
final class WordPressFeedSourceTest extends TestCase
{
    private const string BROKEN_FEED = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
          <channel>
            <item>
              <title><![CDATA[A &#8211; <em>B</em>]]></title>
              <link>https://sanyoauto.jp/1/</link>
              <pubDate>Mon, 12 Oct 2026 01:00:00 +0000</pubDate>
              <guid isPermaLink="false">https://sanyoauto.jp/?p=1</guid>
              <description><![CDATA[要約 [&#8230;]]]></description>
              <content:encoded><![CDATA[<p>本文</p>]]></content:encoded>
            </item>
            <item>
              <title>日付なし</title>
              <link>https://sanyoauto.jp/2/</link>
              <guid isPermaLink="false">https://sanyoauto.jp/?p=2</guid>
            </item>
            <item>
              <title>番号なし</title>
              <link>https://sanyoauto.jp/3/</link>
              <pubDate>Mon, 12 Oct 2026 00:00:00 +0000</pubDate>
              <guid isPermaLink="false">https://sanyoauto.jp/3/</guid>
            </item>
            <item>
              <title>日付が壊れている</title>
              <link>https://sanyoauto.jp/4/</link>
              <pubDate>yesterday</pubDate>
              <guid isPermaLink="false">https://sanyoauto.jp/?p=4</guid>
            </item>
            <item>
              <title><![CDATA[<em></em>]]></title>
              <link>https://sanyoauto.jp/5/</link>
              <pubDate>Mon, 12 Oct 2026 00:00:00 +0000</pubDate>
              <guid isPermaLink="false">https://sanyoauto.jp/?p=5</guid>
            </item>
          </channel>
        </rss>
        XML;

    /**
     * @return void
     */
    #[Test]
    public function parsesEveryItemOfTheFixtures(): void
    {
        foreach ([
            [WordPressSite::isesaki(), 'wordpress/isesaki-feed.xml'],
            [WordPressSite::kawaguchiNews(), 'wordpress/kawaguchi-news-feed.xml'],
            [WordPressSite::kawaguchiInterview(), 'wordpress/kawaguchi-interview-feed.xml'],
        ] as [$site, $fixture]) {
            $result = $this->source($site, Fixtures::read($fixture))->fetch(null);

            self::assertCount(10, $result->articles, $fixture);
            self::assertSame([], $result->failures, $fixture);
        }
    }

    /**
     * REST の投稿 ID と同じ番号を guid から取る。保存済みの (source, id) と二重にならないため。
     *
     * @return void
     */
    #[Test]
    public function mapsTheFirstIsesakiItem(): void
    {
        $article = $this->source(WordPressSite::isesaki(), Fixtures::read('wordpress/isesaki-feed.xml'))->fetch(null)->articles[0];

        self::assertSame('isesaki', $article->source);
        self::assertSame('伊勢崎オートレース', $article->sourceName);
        self::assertSame('7355', $article->id);
        self::assertSame('https://www.isesaki-auto.jp/7355/', $article->url);
        self::assertSame('サンケイスポーツ杯ＧⅡレジェンドカップ　イベント情報について', $article->title);
        self::assertSame(['イベント'], $article->categories);
        self::assertSame('2026-11-29T23:00:09+09:00', $article->publishedAt->format(DATE_ATOM));
        self::assertSame('Asia/Tokyo', $article->publishedAt->getTimezone()->getName());
        self::assertNotNull($article->summary);
        self::assertStringStartsWith('サンケイスポーツ杯ＧⅡレジェンドカップ イベント情報についてお知らせいたします｡', $article->summary);
        self::assertStringEndsWith('[…]', $article->summary);
        self::assertNotNull($article->bodyText);
        // <br /> の後ろの改行も改行として残るので空行が入る（既存の BodyNormalizer の挙動。REST の本文と同じ）
        self::assertStringStartsWith("サンケイスポーツ杯ＧⅡレジェンドカップ\n\nイベント情報についてお知らせいたします｡", $article->bodyText);
        self::assertNull($article->thumbnailUrl);
    }

    /**
     * 伊勢崎は本文が空の投稿が多い（REST と同じ）。
     *
     * @return void
     */
    #[Test]
    public function keepsIsesakiItemsWithEmptyBodies(): void
    {
        $article = $this->source(WordPressSite::isesaki(), Fixtures::read('wordpress/isesaki-feed.xml'))->fetch(null)->articles[1];

        self::assertSame('7372', $article->id);
        self::assertSame('オートレースふなばしPRESENTS黒潮杯　優勝者は青山周平選手', $article->title);
        self::assertSame(['お知らせ'], $article->categories);
        self::assertNull($article->summary);
        self::assertNull($article->bodyHtml);
        self::assertNull($article->bodyText);
    }

    /**
     * guid のホストはサイトの移転前のもの（http や別ドメイン）が残っていることがある。番号だけを見る。
     *
     * @return void
     */
    #[Test]
    public function takesTheIdFromTheGuidRegardlessOfItsHost(): void
    {
        $isesaki = $this->source(WordPressSite::isesaki(), Fixtures::read('wordpress/isesaki-feed.xml'))->fetch(null)->articles;
        $kawaguchi = $this->source(WordPressSite::kawaguchiNews(), Fixtures::read('wordpress/kawaguchi-news-feed.xml'))->fetch(null)->articles;

        self::assertSame('7251', $isesaki[9]->id);
        self::assertSame('1672', $kawaguchi[3]->id);
        self::assertSame('https://www.kawaguchiauto.jp/news/fanservice/', $kawaguchi[3]->url);
    }

    /**
     * @return void
     */
    #[Test]
    public function mapsKawaguchiNews(): void
    {
        $article = $this->source(WordPressSite::kawaguchiNews(), Fixtures::read('wordpress/kawaguchi-news-feed.xml'))->fetch(null)->articles[0];

        self::assertSame('kawaguchi', $article->source);
        self::assertSame('川口オートレース', $article->sourceName);
        self::assertSame('13913', $article->id);
        self::assertSame('https://www.kawaguchiauto.jp/news/20261202/', $article->url);
        self::assertSame('【12月7日～9日】「第5回大成ロテック杯」イベントについて(カレンダー即売会のお知らせ追加)', $article->title);
        // news の分類は独自タクソノミーで、フィードの category には出ない
        self::assertSame([], $article->categories);
        self::assertSame('2026-12-03T20:23:30+09:00', $article->publishedAt->format(DATE_ATOM));
        self::assertSame('https://www.kawaguchiauto.jp/wp-content/uploads/2026/12/ballpen.jpg', $article->thumbnailUrl);
    }

    /**
     * @return void
     */
    #[Test]
    public function prependsFixedCategoriesForKawaguchiInterview(): void
    {
        $article = $this->source(WordPressSite::kawaguchiInterview(), Fixtures::read('wordpress/kawaguchi-interview-feed.xml'))->fetch(null)->articles[0];

        self::assertSame('kawaguchi', $article->source);
        self::assertSame('13890', $article->id);
        self::assertSame('https://www.kawaguchiauto.jp/interview/20261125/', $article->url);
        self::assertSame(['選手インタビュー'], $article->categories);
        self::assertSame('https://www.kawaguchiauto.jp/wp-content/uploads/2026/11/winner_20261125.jpg', $article->thumbnailUrl);
        self::assertNotNull($article->bodyText);
        self::assertStringStartsWith("ありがとうございます。\n優勝したかったですけど", $article->bodyText);
    }

    /**
     * @return void
     */
    #[Test]
    public function filtersBySinceInclusive(): void
    {
        $source = $this->source(WordPressSite::isesaki(), Fixtures::read('wordpress/isesaki-feed.xml'));

        $sameSecond = $source->fetch(new DateTimeImmutable('2026-11-29 10:00:28 +09:00'))->articles;
        $oneSecondLater = $source->fetch(new DateTimeImmutable('2026-11-29 10:00:29 +09:00'))->articles;

        self::assertCount(3, $sameSecond);
        self::assertSame('7095', $sameSecond[2]->id);
        self::assertCount(2, $oneSecondLater);
    }

    /**
     * @return void
     */
    #[Test]
    public function skipsBrokenItems(): void
    {
        $result = $this->source(WordPressSite::sanyo(), self::BROKEN_FEED)->fetch(null);

        self::assertCount(1, $result->articles);
        self::assertSame('1', $result->articles[0]->id);
        self::assertSame('A – B', $result->articles[0]->title);
        self::assertSame('要約 […]', $result->articles[0]->summary);
        self::assertSame('<p>本文</p>', $result->articles[0]->bodyHtml);
        self::assertSame([], $result->articles[0]->categories);
        self::assertCount(4, $result->failures);
        self::assertSame('sanyo', $result->failures[0]->source);
        self::assertSame('https://sanyoauto.jp/2/', $result->failures[0]->url);
        self::assertSame('Feed item is missing link, title, guid, or pubDate.', $result->failures[0]->message);
        self::assertSame('Could not derive the post id from the guid "https://sanyoauto.jp/3/".', $result->failures[1]->message);
        self::assertSame('Unparseable pubDate "yesterday".', $result->failures[2]->message);
        self::assertSame('Feed item title is empty.', $result->failures[3]->message);
    }

    /**
     * REST が閉じられても、フィードは別の口なので取れる。フィード自体が落ちたら例外のまま Collector へ返す。
     *
     * @return void
     */
    #[Test]
    public function propagatesFeedFailures(): void
    {
        $this->expectException(HttpException::class);

        $this->source(WordPressSite::isesaki(), '', 500)->fetch(null);
    }

    /**
     * @return void
     */
    #[Test]
    public function presetsPointAtTheRightFeeds(): void
    {
        self::assertSame('https://www.kawaguchiauto.jp/news/feed/', WordPressSite::kawaguchiNews()->feedUrl());
        self::assertSame('https://www.kawaguchiauto.jp/interview/feed/', WordPressSite::kawaguchiInterview()->feedUrl());
        self::assertSame('https://www.isesaki-auto.jp/feed/', WordPressSite::isesaki()->feedUrl());
        self::assertSame('https://sanyoauto.jp/feed/', WordPressSite::sanyo()->feedUrl());
    }

    /**
     * @param \Shimomo\AutoraceNewsCollector\Sources\WordPressSite $site
     * @param string $feed
     * @param int $status
     * @return \Shimomo\AutoraceNewsCollector\Sources\WordPressFeedSource
     */
    private function source(WordPressSite $site, string $feed, int $status = 200): WordPressFeedSource
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($site, $feed, $status): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame($site->feedUrl(), $url);

            return new MockResponse($feed, ['http_code' => $status]);
        });

        return new WordPressFeedSource($site, new HttpFetcher($client, new SpySleeper(), 0.0));
    }
}
