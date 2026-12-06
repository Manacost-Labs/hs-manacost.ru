# «Значки Hearthstone» в редакторе статей

Значки вставляются в статьи как `<img class="hs-inline-image hs-game-icon">` со ссылкой на файл
в этой папке. Опубликованные статьи хранят эти адреса: файлы нельзя переименовывать, перемещать
или удалять — только добавлять новые.

Источники (уже используются проектами Manacost):

- классы, мана, камни редкости — `manacost-arena` `public/class_icon/ui`, `public/assets`;
- атака и здоровье — `manacost-arena` `public/constructed-filter-icons`
  ([Hearthstone Wiki, Game assets](https://hearthstone.wiki.gg/wiki/Category:Game_assets));
- броня и типы существ — `wordpress/mu-plugins/hs-bg-heroes/assets`;
- уровни таверны — `wordpress/mu-plugins/hs-bg-games/assets`;
- портреты героев (`hero-*`), силы героев (`power-*`), огонёк и стрелка (`deco-flame`, `deco-arrow`) —
  оформление восстановленных VIP-статей (медиатека hs-manacost.ru, загрузки 2026/12);
- винтики, заклёпка и звезда (`deco-screw*`, `deco-rivet`, `deco-star`) нарисованы для проекта по
  образцу винтиков на плашках Hearthstone.

Значки вставляются «в строку» (высотой с текст) или «крупно слева» (в своём размере, с обтеканием).
Файлы уменьшены до 64 px по большей стороне и сохранены в WebP; у типов существ фон обрезан по
кругу. Hearthstone и исходные игровые изображения принадлежат Blizzard Entertainment.
