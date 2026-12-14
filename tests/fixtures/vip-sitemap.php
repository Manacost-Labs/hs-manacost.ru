<?php
define('ABSPATH', '/');
require dirname(__DIR__,2).'/ops/seo/vip-sitemap.php';
function check($ok) { if (!$ok) throw new RuntimeException('Unexpected decision'); }
function refused($fn) { try { $fn(); } catch (RuntimeException $error) { return; } check(false); }
check(count(HS_VIP_Sitemap::POSTS) === 60);
check(count(array_unique(HS_VIP_Sitemap::POSTS)) === 60);
check(HS_VIP_Sitemap::transition(['enabled','enabled'],'dry_run') === 'disabled');
check(HS_VIP_Sitemap::transition(['disabled'],'apply') === null);
check(HS_VIP_Sitemap::transition(['disabled'],'rollback') === 'enabled');
check(HS_VIP_Sitemap::transition(['enabled'],'rollback') === null);
refused(fn()=>HS_VIP_Sitemap::transition(['disabled','enabled'],'apply'));
refused(fn()=>HS_VIP_Sitemap::transition(['enabled'],'typo'));
refused(fn()=>HS_VIP_Sitemap::transition([],'apply'));
refused(fn()=>HS_VIP_Sitemap::transition(['invalid'],'rollback'));
refused(fn()=>HS_VIP_Sitemap::verify([482=>[320655,'/changed/','https://kolodahearthstone.com/']]));
echo "PASS\n";
