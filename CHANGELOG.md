# Changelog

## Unreleased

## 0.3.0 - 2026-12-03

### Added

- `Sources\WordPressFeedSource`（WordPress の RSS 2.0 を読む。記事 ID は guid の `p=` で、REST の投稿 ID と同じ番号）
- `WordPressSite::feedUrl()`（posts は `/feed/`、独自の投稿タイプは `/{種類}/feed/`）

### Changed

- `Collector::default()` の川口（news・interview）と伊勢崎を REST から RSS に替えた。両サイトが REST API をログイン必須にしたため（HTTP 401 `rest_login_required`。川口は 2026-11-08 ごろ、伊勢崎は 2026-12-01）。浜松・山陽は REST のまま
- RSS で取る川口・伊勢崎は1回に最新10件だけで、アイキャッチ（`thumbnailUrl` は本文先頭の画像）と川口のお知らせの独自の分類が取れない

## 0.2.0 - 2026-10-13

### Added

- `Collector::only()` / `Collector::without()` でソースキーによる絞り込み。未知のキーと空の `only()` は `InvalidArgumentException`
- `Collector::default()` の `maxPages` 引数（WordPress 4場で `since` 指定時のページ送り上限）
- `Article::toArray()`（snake_case。`id` は `source_id`）
- `Sources\ArraySource`（テスト用。渡した記事を返す）

### Changed

- `Collector::collect()` の `since` が `DateTimeInterface` を受ける（Laravel の `now()` など mutable な値もそのまま渡せる）。後方互換あり

## 0.1.0 - 2026-10-13

### Added

- AUTORACE.JP の RSS、日刊スポーツの Atom と記事ページ、川口・伊勢崎・浜松・山陽の WordPress REST、公式 YouTube から記事を集める `Collector`
