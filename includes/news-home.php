<?php
/** Три свежие новости для главной страницы. */
if (empty($latestNews)) return;
$newsEscape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<section class="rd-section tight news-home" aria-labelledby="latest-news">
  <div class="rd-wrap">
    <div class="rd-section-head">
      <h2 class="rd-section-title" id="latest-news">Новости для педагогов</h2>
      <a href="/novosti/" class="news-more">Все новости <span aria-hidden="true">→</span></a>
    </div>
    <div class="news-grid">
      <?php foreach ($latestNews as $story):
          $newsTime = News::date($story['published_at']); ?>
        <article class="news-tile">
          <a class="news-link" href="<?= $newsEscape(News::url($story)) ?>">
            <img src="<?= $newsEscape($story['cover_url']) ?>" width="1200" height="630" alt="" loading="lazy">
            <div class="news-meta">
              <span><?= $newsEscape(News::CATEGORIES[$story['category']]) ?></span>
              <time datetime="<?= $newsTime->format(DATE_ATOM) ?>"><?= $newsTime->format('d.m.Y, H:i') ?> мск</time>
            </div>
            <h3><?= $newsEscape($story['title']) ?></h3>
          </a>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
