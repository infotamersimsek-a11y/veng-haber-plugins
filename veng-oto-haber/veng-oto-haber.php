<?php
/**
 * Plugin Name: Oto Haber AI
 * Description: RSS kaynaklarından otomatik haber çeker, Claude ile editöryel kurallara göre yeniden yazar ve yayınlar. Tema bağımsız çalışır, hangi tema aktif olursa olsun devam eder.
 * Version: 1.0.75
 * Author: Veng Haber
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Sunucuyu yormamak için günlük en fazla bu kadar haber eklenir.
define( 'VENG_OH_DAILY_CAP', 15 );
// Dünya (yabancı) kaynaklardan günlük en fazla bu kadar haber alınır — sert sınır,
// aşılınca o kaynaklardan gelen adaylar o gün için hiç değerlendirilmez.
define( 'VENG_OH_WORLD_DAILY_CAP', 2 );
// Kürt bölgesi kaynaklarından günlük en az bu kadar haber hedeflenir — aday varsa
// önce bu kaynaklardan seçilir, kalan boşluk normal sıralamayla doldurulur.
define( 'VENG_OH_KURDISH_DAILY_MIN', 8 );
// Bölge hedefi (yukarıdaki) genel toplamı garanti eder ama TEK TEK kaynakları değil —
// Kürt bölgesi hedefine başka kaynaklardan (ör. Rudaw, Mücadele Gazetesi) ulaşılınca
// sistem "zorla seç" modundan çıkıyor, bu da bazı kaynakların (ör. Mezopotamya Ajansı)
// günlerce hiç seçilmemesine yol açabiliyordu — adayı olsa bile diğer kaynaklarla rekabette
// kaybediyordu. Bu yüzden belirli kaynaklara AYRI, kendi günlük asgari sayıları da var;
// bu sayıya henüz ulaşmamış bir kaynağın adayı varsa, diğer her şeyden önce o seçilir.
define( 'VENG_OH_SOURCE_DAILY_MINS', array(
	'Mezopotamya Ajansı' => 3,
	'Channel8'            => 2,
) );
// Amedspor/bölge kulüpleri spor haberleri günlük 30 sınırının DIŞINDA sayılır (ayrı,
// ek bir hak) — ama bu da sınırsız değil, haber yoğunluğuna göre günlük en fazla bu kadar.
define( 'VENG_OH_REGIONAL_SPORTS_DAILY_CAP', 4 );
// Haberler sadece bu saat aralığında (site saatine göre) çekilir.
define( 'VENG_OH_ACTIVE_HOUR_START', 6 );
define( 'VENG_OH_ACTIVE_HOUR_END', 22 );
// Saat başı çalışan taramada en fazla bu kadar yeni haber eklenir — sabit değil,
// günlük sınırın aktif saat sayısına bölünmesiyle kendiliğinden hesaplanır.
define( 'VENG_OH_RUN_CAP', (int) ceil( VENG_OH_DAILY_CAP / ( VENG_OH_ACTIVE_HOUR_END - VENG_OH_ACTIVE_HOUR_START ) ) );

// Otomatik güncelleme: GitHub'daki paylaşılan depoyu kontrol eder, "Güncelleme mevcut" bildirimini
// wp-admin'de gösterir — artık zip indirip elle yüklemeye gerek yok.
if ( file_exists( __DIR__ . '/puc/plugin-update-checker.php' ) ) {
	require_once __DIR__ . '/puc/plugin-update-checker.php';
	$veng_oh_update_checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/infotamersimsek-a11y/veng-haber-plugins/',
		__FILE__,
		'veng-oto-haber'
	);
	$veng_oh_update_checker->setBranch( 'main' );
	$veng_oh_vcs_api = $veng_oh_update_checker->getVcsApi();
	$veng_oh_vcs_api->enableReleaseAssets( '/^veng-oto-haber\.zip$/' );
	// Aynı GitHub deposunu 3 eklenti + tema paylaşıyor — filtre olmadan PUC depodaki
	// EN SON release'i (hangi bileşene ait olduğuna bakmadan) alıyor, bu da "yeni sürüm
	// var" bildirimi yanlış bileşenin (ör. veng-cache'in) sürümünü göstermesine yol
	// açıyordu. Oto Haber etiketleri sade "vX.Y.Z" (eksiz) olduğu için sadece onları eşler.
	$veng_oh_vcs_api->setReleaseVersionFilter( '/^\d+\.\d+\.\d+$/' );
}

/**
 * Gerçek, doğrulanmış Türkçe/Türkiye'de yayın yapan haber kaynakları.
 * 'type' => 'rss' (varsayılan) klasik RSS/Atom/RDF; 'newssitemap' Google
 * News sitemap formatı (özet/görsel yok, madde başına ayrıca makale
 * sayfasından og:description/og:image çekilir).
 *
 * Mezopotamya Ajansı: "44" alan adı Ankara 1. Sulh Ceza Hâkimliği'nin 2026/13886 D.İş
 * sayılı kararıyla engellendi (2026-10-08), yerine site sahibinin verdiği "45" elle
 * eklendi. BİLİNÇLİ OLARAK otomatik "engellenince bir sonraki numaraya geç" mekanizması
 * KURULMADI — bu mahkeme kararlarını sistematik atlatan bir altyapı olurdu. Alan adı
 * tekrar değişirse (büyük ihtimalle değişecek) site sahibi yeni adresi bildirip bu
 * satırın elle güncellenmesini istemeli; kendiliğinden bir sonrakine geçmez.
 *
 * Dışarıda bırakılanlar (araştırılıp bilinçli olarak eklenmedi):
 * - Ajansa Welat (ajansawelat1.com) / Azadiya Welat: 2016'da "terör örgütü
 *   propagandası" gerekçesiyle KHK ile kapatıldı; "1" ekli alan adı, bloke
 *   edilen Kürt yayın organlarında sık görülen yedek-domain deseniyle
 *   örtüşüyor. Aynı sebeple alınmıyor — istenen "ekran görüntüsü al, Word'e
 *   aktar, sisteme yükle" yöntemi de bu kısıtı dolaşmak için kullanılmıyor.
 * Amida Haber: JS ile render edilen site, ne RSS ne sitemap'te gerçek
 * makale listesi var, sayfa kaynağında da gömülü veri yok — sunucu tarafı
 * PHP ile güvenilir çekilemiyor. Çalışan bir RSS/API adresi bulunursa
 * eklenebilir.
 * Rudaw: RSS/sitemap yok ama anasayfanın kendi gömülü verisinden
 * (veng_oh_parse_rudaw_embedded) çekiliyor — resmi bir API olmadığından
 * Rudaw sitesini yeniden tasarlarsa bu kaynak sessizce 0 haber dönebilir.
 * Sputnik Türkiye: kaldırıldı — görsellerinin üzerinde kendi logo/yazı
 * tasarımı gömülü, Veng Haber kart/slider tasarımına uymuyor.
 */
/**
 * Her kaynağın 'region' etiketi (kurdish/world/other) günlük kota mantığında kullanılır
 * (bkz. VENG_OH_WORLD_DAILY_CAP, VENG_OH_KURDISH_DAILY_MIN) — 'category' alanıyla
 * KARIŞTIRILMASIN, o sadece WP kategorisi için varsayılan değer.
 */
function veng_oh_feeds() {
	// Bazı siteler "bot" geçen User-Agent'ları engelliyor (ör. Channel8, Cloudflare arkasında) —
	// normal tarayıcı gibi görünen bu UA ile denenir.
	$browser_ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

	$feeds = array(
		array( 'url' => 'https://feeds.bbci.co.uk/turkce/rss.xml', 'category' => 'dunya', 'source' => 'BBC Türkçe', 'region' => 'world' ),
		array( 'url' => 'http://rss.dw.com/rdf/rss-tur-all', 'category' => 'dunya', 'source' => 'DW Türkçe', 'region' => 'world' ),
		array( 'url' => 'https://feeds.feedburner.com/euronews/tr/home', 'category' => 'dunya', 'source' => 'Euronews Türkçe', 'region' => 'world' ),
		array( 'url' => 'http://www.evrensel.net/rss/haber.xml', 'category' => 'gundem', 'source' => 'Evrensel', 'region' => 'other' ),
		array( 'url' => 'https://www.birgun.net/rss/home', 'category' => 'gundem', 'source' => 'BirGün', 'region' => 'other' ),
		array( 'url' => 'https://www.mucadelegazetesi.com.tr/sitemap-news.xml', 'category' => 'gundem', 'source' => 'Mücadele Gazetesi', 'type' => 'newssitemap', 'region' => 'other' ),
		// Anasayfa kullanılıyor (kategori sayfasının veri yapısı farklı, ayrıştırıcı orada
		// çalışmıyor) — veng_oh_parse_rudaw_embedded() zaten sadece "kurdistan" kategorili
		// öğeleri süzüyor, diğer kategoriler (dünya/Ortadoğu/Türkiye) hiç dönmüyor.
		array( 'url' => 'https://www.rudaw.net/turkish', 'category' => 'dunya', 'source' => 'Rudaw', 'type' => 'rudaw_embedded', 'region' => 'kurdish' ),
		array( 'url' => 'https://bianet.org/rss/bianet', 'category' => 'gundem', 'source' => 'Bianet', 'region' => 'kurdish' ),
		// Amed Times: Diyarbakır bölgesi haber sitesi, genel haber akışı Amedspor ve bölge
		// kulüpleri haberlerini de içeriyor (Amedspor'a özel kategori feed'i boştu, bu yüzden
		// genel akış kullanılıyor — veng_oh_classify_category_slug zaten spor olanları ayırır).
		array( 'url' => 'https://www.amedtimes.com.tr/rss/news', 'category' => 'gundem', 'source' => 'Amed Times', 'region' => 'kurdish' ),
		// Channel8: PUK/KRG çevresine bağlı, 2023'te kurulmuş Kürt haber kanalı (Mezopotamya
		// Ajansı/Medya TV soyundan farklı, bilinen bir yasak/mahkeme kararı yok).
		// Channel8'in RSS'i yok ama düz bir sitemap.xml'i var (<loc> URL listesi, başlık/özet
		// yok) — veng_oh_parse_channel8_sitemap() her haber linkinin kendi sayfasından
		// og:title/og:description/og:image'ını ayrıca çekiyor.
		array( 'url' => 'https://channel8.com/turkce/sitemap.xml', 'category' => 'gundem', 'source' => 'Channel8', 'region' => 'kurdish', 'user_agent' => $browser_ua, 'type' => 'channel8_sitemap' ),
		// Hiper-yerel bölge gazeteleri: her il için en az bir yerel kaynak — Mardin maçı,
		// Van'da spor, Mardin/Urfa'da çöl tozu fırtınası gibi mainstream/dünya kaynaklarının
		// hiç yakalamadığı il-bazlı haberler (kaza, hava olayı, yerel spor) için.
		array( 'url' => 'https://vanhabermerkezi.com/rss.xml', 'category' => 'gundem', 'source' => 'Van Haber Merkezi', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.wanhaber.com/rss', 'category' => 'gundem', 'source' => 'Wan Haber', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.mardingzt.com/feed/', 'category' => 'gundem', 'source' => 'Mardin GZT', 'region' => 'kurdish' ),
		array( 'url' => 'https://mardinhaber.com.tr/rss', 'category' => 'gundem', 'source' => 'Mardin Haber', 'region' => 'kurdish', 'user_agent' => $browser_ua, 'timeout' => 15 ),
		array( 'url' => 'https://www.sanliurfagazetesi.com/rss', 'category' => 'gundem', 'source' => 'Şanlıurfa Gazetesi', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.batmanburada.com.tr/feed/', 'category' => 'gundem', 'source' => 'Batman Burada', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.batmanpusula.com/rss', 'category' => 'gundem', 'source' => 'Batman Pusula', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.colemerghaber.com/rss', 'category' => 'gundem', 'source' => 'Çolemêrg Haber', 'region' => 'kurdish' ),
		array( 'url' => 'https://sirnakhaber73.com/service/rss.php', 'category' => 'gundem', 'source' => 'Şırnak Haber73', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.siirttesonsoz.com/xml/rss.php', 'category' => 'gundem', 'source' => 'Siirt\'te Sonsöz', 'region' => 'kurdish', 'user_agent' => $browser_ua, 'timeout' => 20 ),
		array( 'url' => 'https://www.agri04haber.com/rss', 'category' => 'gundem', 'source' => 'Ağrı04Haber', 'region' => 'kurdish' ),
		array( 'url' => 'https://haber49.net/rss', 'category' => 'gundem', 'source' => 'Haber49 (Muş)', 'region' => 'kurdish' ),
		array( 'url' => 'https://www.bitlishaber13.net/rss', 'category' => 'gundem', 'source' => 'Bitlis Haber13', 'region' => 'kurdish' ),
	);

	// Mezopotamya Ajansı: alan adı mahkeme kararıyla sık sık engelleniyor, otomatik bir
	// sonraki numaraya geçme mekanizması bilinçli kurulmadı. Bunun yerine adres Oto Haber
	// ayarlarından (veng_oh_mezopotamya_url) elle girilir/güncellenir; boşsa kaynak atlanır.
	// RSS'i yok — anasayfanın KENDİSİ taranıyor (bkz. veng_oh_parse_mezopotamya), bu yüzden
	// '/feed/' EKLENMEZ, kullanıcının girdiği ana sayfa adresi doğrudan kullanılır.
	$mezopotamya_url = trim( get_option( 'veng_oh_mezopotamya_url', '' ) );
	if ( $mezopotamya_url ) {
		$feeds[] = array( 'url' => rtrim( $mezopotamya_url, '/' ) . '/', 'category' => 'gundem', 'source' => 'Mezopotamya Ajansı', 'sslverify' => false, 'region' => 'kurdish', 'type' => 'mezopotamya_embedded' );
	}

	// Site sahibinin isteğiyle GEÇİCİ olarak durduruldu (2026-10-19) — bu iki kaynağın
	// og:meta taraması bozuk/eksik içerik üretip rewrite'ı başarısız kılıyordu, taslağa
	// düşen haberlerin çoğu bunlardan geliyordu. Tekrar açmak için diziyi boşalt.
	$veng_oh_temporarily_disabled_sources = array( 'Channel8', 'Mezopotamya Ajansı' );
	$feeds = array_values( array_filter( $feeds, function ( $f ) use ( $veng_oh_temporarily_disabled_sources ) {
		return ! in_array( $f['source'], $veng_oh_temporarily_disabled_sources, true );
	} ) );

	return $feeds;
}

function veng_oh_strip( $str ) {
	$str = preg_replace( '/<!\[CDATA\[|\]\]>/', '', (string) $str );
	$str = wp_strip_all_tags( $str );
	return trim( html_entity_decode( html_entity_decode( $str, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES, 'UTF-8' ) );
}

/** RSS 2.0 (<item>), RDF/RSS 1.0 (<item rdf:about="...">) ve Atom (<entry>) formatlarını destekler. */
function veng_oh_parse_feed( $xml ) {
	$items = array();
	$is_atom = (bool) preg_match( '/<entry[\s>]/', $xml );
	// \s|> sınırı zorunlu: yoksa RDF feed'lerdeki <items><rdf:Seq>...</rdf:Seq></items>
	// sarmalayıcısı da "<item...>" gibi eşleşip sahte bir haber üretiyor.
	$block_pattern = $is_atom
		? '/<entry(?:\s[^>]*)?>([\s\S]*?)<\/entry>/'
		: '/<item(?:\s[^>]*)?>([\s\S]*?)<\/item>/';

	preg_match_all( $block_pattern, $xml, $blocks );

	foreach ( $blocks[0] as $i => $block ) {
		$pick = function ( $tag ) use ( $block ) {
			if ( preg_match( '/<' . $tag . '(?:\s[^>]*)?>([\s\S]*?)<\/' . $tag . '>/i', $block, $m ) ) {
				return veng_oh_strip( $m[1] );
			}
			return '';
		};

		$title = $pick( 'title' );
		$link = '';
		if ( $is_atom ) {
			if ( preg_match( '/<link[^>]*rel=["\']alternate["\'][^>]*href=["\']([^"\']+)["\']/i', $block, $m )
				|| preg_match( '/<link[^>]*href=["\']([^"\']+)["\']/i', $block, $m )
				|| preg_match( '/<id>([\s\S]*?)<\/id>/i', $block, $m ) ) {
				$link = trim( $m[1] );
			}
		} else {
			$link = $pick( 'link' );
			if ( ! $link && preg_match( '/rdf:about=["\']([^"\']+)["\']/i', $blocks[0][ $i ], $m ) ) {
				$link = trim( $m[1] );
			}
		}
		$summary = $pick( $is_atom ? 'summary' : 'description' );
		$image = veng_oh_extract_image( $block );

		if ( $title && $link ) {
			$items[] = array( 'title' => $title, 'link' => $link, 'summary' => $summary, 'image' => $image );
		}
	}
	return $items;
}

/**
 * Rudaw'ın anasayfası RSS/sitemap sunmuyor (Next.js, tamamen istemci tarafında render
 * ediliyor) — ama sayfanın kendi HTML'ine, kendi ön yüzünün kullandığı ham makale verisi
 * (başlık/özet/görsel/kategori/ID) "self.__next_f.push([1,\"...\"])" bloklarıyla gömülü
 * geliyor. Bunları birleştirip JSON nesnelerini regex ile çıkarıyoruz. Bu resmi bir API
 * değil, Rudaw kendi sitesini yeniden tasarlarsa bu ayrıştırıcı bozulabilir — o durumda
 * sessizce 0 haber döner, cron'u durdurmaz.
 */
function veng_oh_parse_rudaw_embedded( $html ) {
	$items = array();
	if ( ! preg_match_all( '/self\.__next_f\.push\(\[1,(".*?")\]\)/s', $html, $chunks ) ) {
		return $items;
	}
	$full = '';
	foreach ( $chunks[1] as $json_str ) {
		$decoded = json_decode( $json_str );
		if ( null !== $decoded ) {
			$full .= $decoded;
		}
	}
	$pattern = '/\{"ID":(\d+),.*?"Title":"((?:[^"\\\\]|\\\\.)*)".*?"Summary":"((?:[^"\\\\]|\\\\.)*)".*?"imgPath":"([^"]*)".*?"categorySlug":"([a-z]+)"\}/s';
	if ( ! preg_match_all( $pattern, $full, $matches, PREG_SET_ORDER ) ) {
		return $items;
	}
	$seen = array();
	foreach ( $matches as $obj ) {
		$id = $obj[1];
		if ( isset( $seen[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$title = json_decode( '"' . $obj[2] . '"' );
		$summary = json_decode( '"' . $obj[3] . '"' );
		$img_path = $obj[4];
		$cat_slug = $obj[5];
		if ( ! $title ) {
			continue;
		}
		// Anasayfa tüm kategorileri (dünya/Ortadoğu/Türkiye vb.) karışık gösteriyor — site
		// sahibi Rudaw'dan sadece Kürt bölgesiyle ilgili haberleri istedi. "/turkish/kurdistan"
		// sayfasının kendi veri yapısı farklı olduğu (bu ayrıştırıcıyla hiç eşleşmediği, 0 haber
		// döndüğü) için oraya geçmek yerine anasayfada kalıp sadece kategorisi "kurdistan" olan
		// öğeleri süzüyoruz.
		if ( 'kurdistan' !== $cat_slug ) {
			continue;
		}
		$items[] = array(
			'title'   => veng_oh_strip( (string) $title ),
			'link'    => "https://www.rudaw.net/turkish/categories/{$cat_slug}/{$id}",
			'summary' => veng_oh_strip( (string) $summary ),
			'image'   => $img_path ? ( 'https://images.rudaw.net' . $img_path ) : '',
		);
	}
	return $items;
}

/**
 * Mezopotamya Ajansı'nın RSS'i/sitemap'i yok (ne /feed, ne /rss, ne /sitemap.xml —
 * hepsi sessizce anasayfaya düşüyor, framework'ün tanımadığı her adrese anasayfayı
 * basıyor) — ama anasayfanın KENDİSİ gerçek haber kartlarını (başlık+görsel+link) düz
 * HTML olarak içeriyor, Rudaw'daki gibi JS'e gömülü değil. Kart deseni:
 * <a href="/KATEGORI/content/view/ID" class="image-link"><img src="..."></a> ... <h5><a href="AYNI LINK">BAŞLIK</a>
 * Özet listede yok — veng_oh_import_story() eksik özeti zaten kaynak sayfadan
 * (og:description) otomatik tamamlıyor. Ana sayfanın kullandığı alan adı
 * veng_oh_mezopotamya_url ayarından okunur (bağlantılar göreli "/..." biçiminde).
 */
function veng_oh_parse_mezopotamya( $html ) {
	$items = array();
	$base_url = get_option( 'veng_oh_mezopotamya_url', '' );
	$parts = $base_url ? wp_parse_url( $base_url ) : array();
	if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return $items;
	}
	$host = $parts['scheme'] . '://' . $parts['host'];

	$pattern = '/<a href="(\/[A-Za-z-]+\/content\/view\/\d+)"[^>]*class="[^"]*image-link[^"]*"[^>]*>\s*<img[^>]*src="([^"]+)"[^>]*>.*?<a href="\1">\s*([^<]+?)\s*<\/a>/is';
	if ( ! preg_match_all( $pattern, $html, $matches, PREG_SET_ORDER ) ) {
		return $items;
	}
	$seen = array();
	foreach ( $matches as $m ) {
		$path = $m[1];
		if ( isset( $seen[ $path ] ) ) {
			continue;
		}
		$seen[ $path ] = true;
		$title = trim( html_entity_decode( wp_strip_all_tags( $m[3] ), ENT_QUOTES, 'UTF-8' ) );
		if ( ! $title ) {
			continue;
		}
		$img_path = $m[2];
		$items[] = array(
			'title'   => veng_oh_strip( $title ),
			'link'    => $host . $path,
			'summary' => '',
			'image'   => ( 0 === strpos( $img_path, 'http' ) ) ? $img_path : ( $host . $img_path ),
		);
	}
	return $items;
}

/**
 * Channel8'in /turkce/sitemap.xml'i DÜZ bir sitemap (Google News formatı değil, sadece
 * <loc> URL listesi — başlık/özet/görsel yok) ama listelenen /turkce/news/{ID} sayfalarının
 * her biri kendi og:title/og:description/og:image'ını düzgün veriyor. Bu yüzden
 * newssitemap'ten farklı olarak başlığı da BURADA (her URL için ayrı istekle) çekiyoruz —
 * aksi halde adayın başlığı hiç olmazdı. En fazla 6 en yeni haberle sınırlı (sunucuyu
 * yormamak için, saatte bir çalışıyor).
 */
function veng_oh_parse_channel8_sitemap( $xml ) {
	$items = array();
	if ( ! preg_match_all( '/<loc>(https:\/\/channel8\.com\/turkce\/news\/\d+)<\/loc>/i', $xml, $m ) ) {
		return $items;
	}
	// Channel8 bot/VengHaberBot User-Agent'ını Cloudflare arkasında reddedebiliyor (bkz.
	// veng_oh_feeds()'teki ana istek için de aynı sebep) — gerçek tarayıcı gibi görünen UA.
	$browser_ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
	foreach ( array_slice( $m[1], 0, 6 ) as $url ) {
		$meta = veng_oh_fetch_og_meta( $url, $browser_ua );
		if ( empty( $meta['title'] ) ) {
			continue;
		}
		$items[] = array(
			'title'   => veng_oh_strip( $meta['title'] ),
			'link'    => $url,
			'summary' => $meta['summary'],
			'image'   => $meta['image'],
		);
	}
	return $items;
}

/** Google News sitemap formatını ayrıştırır (<url><loc>..</loc><news:title>..</news:title></url>). */
function veng_oh_parse_newssitemap( $xml ) {
	$items = array();
	preg_match_all( '/<url>([\s\S]*?)<\/url>/', $xml, $blocks );
	foreach ( $blocks[1] as $block ) {
		if ( preg_match( '/<loc>([^<]+)<\/loc>/', $block, $lm )
			&& preg_match( '/<news:title>([\s\S]*?)<\/news:title>/', $block, $tm ) ) {
			$items[] = array(
				'title'   => veng_oh_strip( $tm[1] ),
				'link'    => trim( $lm[1] ),
				'summary' => '',
				'image'   => '',
			);
		}
	}
	return $items;
}

/** RSS/sitemap'te özet ya da görsel gelmediyse makale sayfasından og:description / og:image çeker. */
/**
 * <meta property="..." content="..."> içinden content değerini bulur — öznitelik SIRASINA
 * bakmaz (bazı siteler content'i property'den önce yazıyor: <meta content="..." property="...">).
 * Eski kod sadece property-önce sırasını eşleştiriyordu; bu yüzden geçerli bir og:image'ı
 * olan sayfalar bile "görselsiz" sayılıp yanlışlıkla boş bırakılıyordu.
 */
function veng_oh_match_meta_content( $html, $property ) {
	if ( ! preg_match_all( '/<meta\b[^>]*>/i', $html, $tags ) ) {
		return '';
	}
	foreach ( $tags[0] as $tag ) {
		if ( ! preg_match( '/\bproperty=["\']' . preg_quote( $property, '/' ) . '["\']/i', $tag ) ) {
			continue;
		}
		if ( preg_match( '/\bcontent=["\']([^"\']*)["\']/i', $tag, $m ) ) {
			return $m[1];
		}
	}
	return '';
}

function veng_oh_fetch_og_meta( $url, $user_agent = 'Mozilla/5.0 (compatible; VengHaberBot/1.0; +https://venghaber.com)' ) {
	$res = wp_remote_get( $url, array(
		'timeout'    => 12,
		'user-agent' => $user_agent,
	) );
	if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
		return array( 'title' => '', 'summary' => '', 'image' => '' );
	}
	$html = wp_remote_retrieve_body( $res );
	$title = veng_oh_strip( veng_oh_match_meta_content( $html, 'og:title' ) );
	$summary = veng_oh_strip( veng_oh_match_meta_content( $html, 'og:description' ) );
	// HTML özniteliklerinde & işareti &amp; olarak kaçırılır — decode etmeden kullanınca
	// sorgu parametreli görsel URL'leri (ör. Rudaw'ın Next.js image proxy'si) bozuluyordu.
	$image = html_entity_decode( veng_oh_match_meta_content( $html, 'og:image' ), ENT_QUOTES, 'UTF-8' );
	return array( 'title' => $title, 'summary' => $summary, 'image' => $image, 'body' => veng_oh_extract_article_text( $html ) );
}

/**
 * Sayfadaki haber metnini (<article> varsa onun, yoksa tüm <p>'ler) çıkarır; kısa/menü benzeri
 * paragrafları atar. Yeniden yazma modeline özetten çok daha zengin kaynak vermek için (en fazla ~4000 karakter).
 */
function veng_oh_extract_article_text( $html ) {
	if ( preg_match( '/<article\b[\s\S]*?<\/article>/i', $html, $m ) ) {
		$html = $m[0];
	}
	$html = preg_replace( '/<(script|style|nav|footer|aside|form)\b[\s\S]*?<\/\1>/i', ' ', $html );
	if ( ! preg_match_all( '/<p\b[^>]*>([\s\S]*?)<\/p>/i', $html, $ms ) ) {
		return '';
	}
	$out = '';
	foreach ( $ms[1] as $p ) {
		$t = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $p ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( mb_strlen( $t ) < 60 ) {
			continue;
		}
		$out .= $t . "\n";
		if ( mb_strlen( $out ) > 4000 ) {
			break;
		}
	}
	return mb_substr( trim( $out ), 0, 4000 );
}

/** Feed öğesinden kapak görseli URL'i çıkarır: media:thumbnail, media:content, enclosure, sonra gömülü <img>. */
function veng_oh_extract_image( $block ) {
	if ( preg_match( '/<media:thumbnail\b[^>]*url=["\']([^"\']+)["\']/i', $block, $m ) ) {
		return $m[1];
	}
	if ( preg_match( '/<media:content\b[^>]*>/i', $block, $tag ) ) {
		$tag_str = $tag[0];
		if ( preg_match( '/url=["\']([^"\']+)["\']/i', $tag_str, $m ) ) {
			$url = $m[1];
			// medium="video" veya .mp4/.webm gibi video uzantılarını görsel sanıp indirme.
			$is_video = false !== stripos( $tag_str, 'medium="video"' ) || preg_match( '/\.(mp4|webm|mov|m3u8|avi)(\?|$)/i', $url );
			if ( ! $is_video ) {
				return $url;
			}
		}
	}
	if ( preg_match( '/<enclosure\b[^>]*>/i', $block, $tag ) && stripos( $tag[0], 'image' ) !== false
		&& preg_match( '/url=["\']([^"\']+)["\']/i', $tag[0], $m ) ) {
		return $m[1];
	}
	if ( preg_match( '/<img\b[^>]*src=["\']([^"\']+)["\']/i', $block, $m ) ) {
		return $m[1];
	}
	return '';
}

function veng_oh_already_imported( $link ) {
	$dups = get_option( 'veng_oh_dup_links', array() );
	if ( is_array( $dups ) && isset( $dups[ $link ] ) && $dups[ $link ] > time() - 2 * DAY_IN_SECONDS ) {
		return true;
	}
	$existing = get_posts( array(
		'post_type'      => 'post',
		'meta_key'       => '_veng_source_url',
		'meta_value'     => $link,
		'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'fields'         => 'ids',
		'posts_per_page' => 1,
		'no_found_rows'  => true,
	) );
	return ! empty( $existing );
}

/**
 * Amedspor ve diğer Kürt bölgesi kulüplerinin spor haberlerinde, genel tarafsızlık
 * kuralının İSTİSNASI olarak "yerel takım perspektifi" uygulanır — mainstream medya
 * (ör. Milliyet, Sporx) büyük/tanınmış rakibi hikayenin öznesi yapıp bölge takımını
 * kenara iterken (kazansa bile), bölgesel gazeteler (ör. Mücadele Gazetesi,
 * mardingzt.com) kendi takımlarını her zaman öznesi yapar — bu siyasi tarafgirlik
 * değil, dünya çapında standart yerel-takım spor gazeteciliği uygulamasıdır. Site
 * sahibinin onayladığı örneklerle (2026-10-12) doğrulandı.
 */
function veng_oh_sports_hometown_rule() {
	return "- SPOR HABERİ İSTİSNASI: Haber Amedspor veya başka bir Kürt bölgesi kulübüyle (Diyarbakır, Mardin, Batman, Urfa, Van, Hakkari, Şırnak, Siirt, Ağrı, Muş, Bitlis illerinden) ilgiliyse, yukarıdaki tarafsızlık kuralının istisnasıdır: bu takımı rakip ne kadar büyük/tanınmış olursa olsun HİKAYENİN ÖZNESİ yap, başlıkta her zaman bu takımın adı özne olsun (rakibin adı asla özne olmasın). Takım kazandıysa coşkulu, 'tarihi zafer' tonunda yaz, taraftar sayısı/sahne büyüklüğü gibi detayları öne çıkar. Takım kaybetti/berabere kaldıysa 'son dakika yıkımı' gibi duygusal ama olgulara sadık bir kayıp çerçevesi kullan, hak ettiğini alamamış gibi sun. (Siyaset/toplum/ekonomi gibi diğer TÜM konularda yukarıdaki tarafsızlık kuralı aynen geçerli, bu istisna SADECE spor için.)\n";
}

/**
 * Kürt bölgesiyle ilgili haberlerde (anma, toplumsal olay, tarih, kültür vb.) mainstream
 * medyanın yumuşattığı/atladığı toplumsal etkiyi ve bölge halkına özgü yerel sesi
 * yansıtmak için — ama bu, belirli bir SİYASİ PARTİ/KİŞİ/KURUMA övgü ya da suçlama
 * anlamına GELMEZ, o kural (genel tarafsızlık) değişmeden geçerli kalır. Site sahibinin
 * onayladığı sınırlarla (2026-10-12) doğrulandı: bölgeyi/halkını övmek serbest,
 * siyasi aktörü övmek/suçlamak yasak.
 */
function veng_oh_regional_voice_rule() {
	return "- BÖLGE SESİ İSTİSNASI: Haber Kürt bölgesinin kendisi, halkı, kültürü veya toplumsal yaşamıyla ilgiliyse, bölgede yaşayan insanlara özgü sıcak, yerel bir ses kullanabilirsin — bölgeyi ve halkını öven bir ton caizdir, mainstream medyanın atladığı/yumuşattığı toplumsal etkiyi ve mağdur/halk deneyimini öne çıkarmaktan çekinme. AMA bu asla belirli bir SİYASİ PARTİ, POLİTİKACI veya KURUMA (belediye, parti vb.) yönelik övgü ya da suçlama anlamına gelmez — onlar hakkında yukarıdaki tarafsızlık kuralı (sadece olgu, övgü/suçlama yok) aynen geçerlidir. Övgü bölgeye/halka yönelik olabilir, bir siyasi aktöre asla.\n";
}

/**
 * Site sahibinin kesin talimatı (2026-10-12): bazı il adları için her zaman yerel/kısa
 * adları kullan, resmi uzun adları KESİNLİKLE kullanma — istisna yok, hiçbir haberde bozulmaz.
 */
function veng_oh_place_name_rule() {
	return "- İL ADI KURALI (KESİN, İSTİSNASIZ): Şu il adlarını metinde ve başlıkta HER ZAMAN kısa/yerel adlarıyla yaz, resmi uzun adlarını ASLA kullanma: Kahramanmaraş değil 'Maraş', Gaziantep değil 'Antep', Şanlıurfa değil 'Urfa'. Bu, il adının TEK BAŞINA geçtiği her yerde değil, başka bir kelimeyle BİRLEŞİK geçtiği her yerde de geçerlidir — ör. kulüp/kurum/takım adları: 'Şanlıurfaspor' değil 'Urfaspor', 'Gaziantepspor' değil 'Antepspor', 'Kahramanmaraşspor' değil 'Maraşspor'. 'Şanlı', 'Gazi', 'Kahraman' gibi önekler hiçbir biçimde, hiçbir kelimenin içinde bile kullanılmaz. Bu kural her türlü haberde geçerlidir, hiçbir durumda bozulmaz.\n";
}

/**
 * Site sahibinin kesin talimatı (2026-11-10): "terörsüz Türkiye" ve türevleri kullanılmaz,
 * yerine "yeni çözüm süreci" denir. Hem istemde yasaklanır hem de çıktıya (ve eski yazılara)
 * veng_oh_fix_terminology() ile uygulanır — model talimata uymasa bile ifade yayına çıkmaz.
 */
function veng_oh_terminology_rule() {
	return "- Terminoloji (KESİN KURAL): \"terörsüz Türkiye\", \"terörsüz Türkiye süreci\" ve benzeri ifadeleri ASLA kullanma; kaynak metinde geçse bile kendi cümlende bunun yerine \"yeni çözüm süreci\" de (başlıkta da böyle). Yalnızca birinin doğrudan tırnak içindeki sözü bunun dışındadır.\n";
}

function veng_oh_fix_terminology( $text ) {
	if ( ! is_string( $text ) || false === mb_stripos( $text, 'terörsüz' ) ) {
		return $text;
	}
	$is_upper = function ( $w ) {
		return mb_substr( $w, 0, 1 ) !== mb_strtolower( mb_substr( $w, 0, 1 ) );
	};
	return preg_replace_callback(
		'/(terörsüz)\s+(t[üu]rk[iıİI]ye)(?:\s+(süre[çc]\p{L}*))?/iu',
		function ( $m ) use ( $is_upper ) {
			$yeni  = $is_upper( $m[1] ) ? 'Yeni' : 'yeni';
			// "Türkiye" her zaman büyük yazılır; büyük harf ölçütü o yüzden "Süreç" kelimesi (başlık yazımı).
			$cozum = ! empty( $m[3] ) && $is_upper( $m[3] ) ? 'Çözüm' : 'çözüm';
			$surec = ! empty( $m[3] ) ? $m[3] : 'süreci';
			return $yeni . ' ' . $cozum . ' ' . $surec;
		},
		$text
	);
}

/** Resmi Anthropic key'i tanımlı mı. */
function veng_oh_claude_available() {
	return (bool) get_option( 'veng_oh_anthropic_api_key' );
}

/** Claude API'sine tek merkezden istek atar. */
function veng_oh_call_claude( $body, $timeout = 40, $purpose = 'diger' ) {
	$official_key = get_option( 'veng_oh_anthropic_api_key' );

	if ( ! $official_key ) {
		return new WP_Error( 'veng_oh_no_key', 'API anahtarı tanımlı değil.' );
	}

	$res = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
		'timeout' => $timeout,
		'headers' => array(
			'content-type'      => 'application/json',
			'x-api-key'         => $official_key,
			'anthropic-version' => '2023-06-01',
		),
		'body'    => wp_json_encode( $body ),
	) );

	if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
		delete_option( 'veng_oh_last_api_error' );
		veng_oh_record_usage( (string) ( $body['model'] ?? '' ), $purpose, wp_remote_retrieve_body( $res ) );
	}

	return $res;
}

/** Çağrı başına token kullanımını amaç+model bazında günlük sayaçlara yazar (son 14 gün). */
function veng_oh_record_usage( $model, $purpose, $response_body ) {
	$data = json_decode( $response_body, true );
	if ( empty( $data['usage'] ) ) {
		return;
	}
	$usage = get_option( 'veng_oh_usage', array() );
	if ( ! is_array( $usage ) ) {
		$usage = array();
	}
	$day = current_time( 'Y-m-d' );
	$key = $purpose . '|' . $model;
	if ( ! isset( $usage[ $day ][ $key ] ) ) {
		$usage[ $day ][ $key ] = array( 'calls' => 0, 'in' => 0, 'out' => 0 );
	}
	$usage[ $day ][ $key ]['calls']++;
	$usage[ $day ][ $key ]['in']  += (int) ( $data['usage']['input_tokens'] ?? 0 );
	$usage[ $day ][ $key ]['out'] += (int) ( $data['usage']['output_tokens'] ?? 0 );
	krsort( $usage );
	update_option( 'veng_oh_usage', array_slice( $usage, 0, 14, true ), false );

	$p     = veng_oh_price_per_mtok( $model );
	$month = veng_oh_month_spend();
	$month['cost'] += (int) ( $data['usage']['input_tokens'] ?? 0 ) / 1e6 * $p[0] + (int) ( $data['usage']['output_tokens'] ?? 0 ) / 1e6 * $p[1];
	update_option( 'veng_oh_usage_month', $month, false );
}

/** Bu ayın tahmini toplam harcaması (ay değişince sıfırlanır). */
function veng_oh_month_spend() {
	$ym    = current_time( 'Y-m' );
	$month = get_option( 'veng_oh_usage_month', array() );
	if ( ! is_array( $month ) || ( $month['ym'] ?? '' ) !== $ym ) {
		$month = array( 'ym' => $ym, 'cost' => 0.0 );
	}
	return $month;
}

function veng_oh_monthly_budget() {
	return max( 1.0, (float) get_option( 'veng_oh_monthly_budget', 60 ) );
}

/** Aylık bütçe dolduysa true: bu durumda yeni haber üretimi (Claude çağrısı) tamamen durur. */
function veng_oh_budget_exceeded() {
	$month = veng_oh_month_spend();
	return $month['cost'] >= veng_oh_monthly_budget();
}

/** Tahmini USD/1M token (girdi, çıktı). Kesin rakam için Console'a bak. */
function veng_oh_price_per_mtok( $model ) {
	// Sonnet 5 tanıtım fiyatı (2/10) 2026-08-31'de bitti; güncel liste fiyatı 3/15.
	return false !== strpos( $model, 'haiku' ) ? array( 1.0, 5.0 ) : array( 3.0, 15.0 );
}

/** Yeniden yazma modeli: varsayılan Haiku (Sonnet'in ~1/3 maliyeti); ayarlardan Sonnet'e alınabilir. */
function veng_oh_rewrite_model() {
	return 'sonnet' === get_option( 'veng_oh_rewrite_model', 'haiku' ) ? 'claude-sonnet-5' : 'claude-haiku-4-5';
}

function veng_oh_render_usage() {
	$usage  = get_option( 'veng_oh_usage', array() );
	$usage  = is_array( $usage ) ? $usage : array();
	$month  = veng_oh_month_spend();
	$budget = veng_oh_monthly_budget();
	$pct    = min( 100, (int) round( $month['cost'] / $budget * 100 ) );
	$class  = $pct >= 100 ? 'bad' : ( $pct >= 80 ? 'warn' : '' );
	$dom    = max( 1, (int) current_time( 'j' ) );
	$dim    = (int) current_time( 't' );
	$proj   = $month['cost'] / $dom * $dim;

	krsort( $usage );
	$by_purpose = array();
	$days       = array();
	foreach ( array_slice( $usage, 0, 7, true ) as $day => $rows ) {
		$d = array( 'calls' => 0, 'in' => 0, 'out' => 0, 'cost' => 0.0 );
		foreach ( $rows as $key => $r ) {
			list( $purpose, $model ) = array_pad( explode( '|', $key, 2 ), 2, '' );
			$p    = veng_oh_price_per_mtok( $model );
			$cost = $r['in'] / 1e6 * $p[0] + $r['out'] / 1e6 * $p[1];
			$by_purpose[ $purpose ] = ( $by_purpose[ $purpose ] ?? 0 ) + $cost;
			$d['calls'] += $r['calls'];
			$d['in']    += $r['in'];
			$d['out']   += $r['out'];
			$d['cost']  += $cost;
		}
		$days[ $day ] = $d;
	}
	arsort( $by_purpose );
	$total7 = array_sum( $by_purpose );
	$colors = array( 'yeniden-yaz' => '#8b5cf6', 'harman' => '#06b6d4', 'gruplama' => '#f59e0b' );
	$k      = function ( $n ) {
		return $n >= 1000 ? number_format( $n / 1000, $n >= 100000 ? 0 : 1 ) . 'K' : (string) (int) $n;
	};
	?>
	<div class="vo-usage">
		<div class="vo-donut" style="--p:<?php echo esc_attr( $pct ); ?>">
			<svg viewBox="0 0 100 100" aria-hidden="true"><circle class="bg" cx="50" cy="50" r="42"/><circle class="fg <?php echo esc_attr( $class ); ?>" cx="50" cy="50" r="42"/></svg>
			<div class="mid"><b>$<?php echo esc_html( number_format( $month['cost'], 2 ) ); ?></b><small>%<?php echo esc_html( $pct ); ?> kullanıldı</small></div>
		</div>
		<div class="vo-ustats">
			<div><small>Aylık bütçe</small><b>$<?php echo esc_html( number_format( $budget, 0 ) ); ?></b></div>
			<div><small>Kalan</small><b>$<?php echo esc_html( number_format( max( 0, $budget - $month['cost'] ), 2 ) ); ?></b></div>
			<div><small>Ay sonu tahmini</small><b class="<?php echo $proj > $budget ? 'vo-no' : 'vo-ok'; ?>">$<?php echo esc_html( number_format( $proj, 0 ) ); ?></b></div>
		</div>
	</div>
	<?php if ( $month['cost'] >= $budget ) : ?>
		<div class="vo-alert"><strong>Bütçe doldu</strong>Yeni haber üretimi ay sonuna kadar durdu.</div>
	<?php elseif ( $pct >= 80 ) : ?>
		<div class="vo-alert warn"><strong>Bütçenin %80'i aşıldı</strong>Ay sonuna kadar yetmeyebilir.</div>
	<?php endif; ?>
	<?php if ( $by_purpose && $total7 > 0 ) : ?>
		<div class="vo-stack">
			<?php foreach ( $by_purpose as $pname => $pcost ) : ?>
				<i style="--w:<?php echo esc_attr( round( $pcost / $total7 * 100, 1 ) ); ?>%;background:<?php echo esc_attr( $colors[ $pname ] ?? '#94a3b8' ); ?>" title="<?php echo esc_attr( $pname . ' $' . number_format( $pcost, 2 ) ); ?>"></i>
			<?php endforeach; ?>
		</div>
		<div class="vo-legend">
			<?php foreach ( $by_purpose as $pname => $pcost ) : ?>
				<span><i style="background:<?php echo esc_attr( $colors[ $pname ] ?? '#94a3b8' ); ?>"></i><?php echo esc_html( $pname ); ?> <b>$<?php echo esc_html( number_format( $pcost, 2 ) ); ?></b></span>
			<?php endforeach; ?>
		</div>
		<table class="vo-table">
			<thead><tr><th>Gün</th><th>Çağrı</th><th>Girdi</th><th>Çıktı</th><th>Tahmini $</th></tr></thead>
			<tbody>
				<?php foreach ( array_slice( $days, 0, 4, true ) as $day => $d ) : ?>
					<tr><td><?php echo esc_html( substr( $day, 5 ) ); ?></td><td><?php echo esc_html( $d['calls'] ); ?></td><td><?php echo esc_html( $k( $d['in'] ) ); ?></td><td><?php echo esc_html( $k( $d['out'] ) ); ?></td><td><b>$<?php echo esc_html( number_format( $d['cost'], 2 ) ); ?></b></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<div class="vo-empty">Henüz kayıt yok. Sayaç, güncellemeden sonraki Claude çağrılarını sayar.</div>
	<?php endif; ?>
	<?php
}

/** Kaynak haberi Veng Haber editöryel kurallarına göre kendi cümleleriyle yeniden yazar. */
function veng_oh_editorial_rewrite( $item, $source ) {
	if ( ! veng_oh_claude_available() ) {
		// Sessizce çıkıp haberi ham özetle eklemek fark edilmiyordu — artık logda görünür.
		veng_oh_log( 'API anahtarı kayıtlı değil, haber yeniden yazılmadan (ham özetle) ekleniyor: ' . $item['title'] );
		return null;
	}

	$prompt = "Aşağıda \"{$source}\" kaynağından alınan bir haberin başlığı ve özeti var. Bunu Veng Haber editöryel kurallarına göre KENDİ CÜMLELERİNLE, özgün biçimde yeniden yaz. Birebir kopyalama veya sadece kelime değiştirme KESİNLİKLE yasak — cümle yapısını, sıralamayı, paragraf akışını değiştir; kaynaktaki cümleleri olduğu gibi veya yakın eşanlamlılarla geçirme, bilgiyi kendi kurduğun yeni cümlelerle anlat.\n\n"
		. "Editöryel kurallar (BBC Türkçe tarzı hedeflenir):\n"
		. "- Türkçe, ölçülü, sade, doğrudan haber dili kullan; BBC Türkçe'deki gibi resmi ama anlaşılır bir ton benimse.\n"
		. "- İlk cümlede konunun özünü doğrudan ver (inverted pyramid); dramatik/duygusal sıfatlar, ünlem, abartı kullanma.\n"
		. "- Hiçbir taraf/kişi/kurum/örgüt lehine veya aleyhine yorum, övgü ya da suçlama içermesin; yalnızca bilinen olguları aktar.\n"
		. "- İddia/açıklama niteliğindeki ifadeleri \"iddia edildi\", \"açıklandı\", \"belirtildi\" gibi temkinli atıf kalıplarıyla ver, kesin doğru gibi sunma.\n"
		. "- Uydurma detay, sayı, isim veya alıntı ekleme; yalnızca verilen bilgiyle sınırlı kal, belirsizse genel ifade kullan. Bağlam/arka plan eklerken de aynı kural geçerli: sadece genel bilinen, tartışmasız arka plan bilgisi (ör. 'X kurumu daha önce de bu konuda açıklama yapmıştı' türünden) ekle, spekülasyon/tahmin/yorum katma.\n"
		. "- Orijinal metinde geçen sayıları (skor, tarih, miktar, yaş, istatistik vb.) OLDUĞU GİBİ koru — yeniden yazarken yuvarlamaya, değiştirmeye veya yanlış hatırlamaya çalışma, aynen aktar.\n"
		. veng_oh_sports_hometown_rule()
		. veng_oh_regional_voice_rule()
		. veng_oh_place_name_rule()
		. veng_oh_terminology_rule()
		. "- Magazinsel/abartılı ifadelerden kaçın, gazetecilik standardına uygun ol.\n\n"
		. 'Orijinal başlık: "' . $item['title'] . "\"\n"
		. 'Orijinal özet: "' . mb_substr( $item['summary'], 0, 600 ) . "\"\n"
		. ( ! empty( $item['body'] ) ? 'Kaynağın haber metni (tek bilgi kaynağın bu; metindeki önemli olguları, kişileri, yerleri, sayıları eksiksiz ve doğru aktar, ama cümleleri KOPYALAMA):' . "\n\"\"\"\n" . $item['body'] . "\n\"\"\"\n" : '' )
		. "\n"
		. "Şunu JSON olarak döndür (başka hiçbir şey yazma):\n"
		. '{"title": "...", "summary": "...", "content_html": "<p>...</p><p>...</p><p>...</p>"}' . "\n"
		. 'content_html 4-6 paragraf olsun: ilk paragraf olayın özü (kim, ne, nerede, ne zaman), sonrakiler ayrıntılar, kaynaktaki açıklamalar/atıflar ve bağlam. Sadece tek cümleyi tekrar etme; kaynak metindeki önemli bilgilerin hiçbirini atlama. Başlık kısa, bilgilendirici ve tıklama tuzağı içermeyen bir haber başlığı olsun; "summary" 1-2 cümlelik net özet olsun.';

	$res = veng_oh_call_claude( array(
		'model'      => veng_oh_rewrite_model(),
		'max_tokens' => 3500,
		'messages'   => array( array( 'role' => 'user', 'content' => $prompt ) ),
	), 60, 'yeniden-yaz' );

	if ( is_wp_error( $res ) ) {
		veng_oh_log( 'Anthropic isteği başarısız: ' . $res->get_error_message() );
		veng_oh_record_api_error( $res->get_error_message() );
		return null;
	}
	if ( wp_remote_retrieve_response_code( $res ) !== 200 ) {
		veng_oh_log( 'Anthropic API ' . wp_remote_retrieve_response_code( $res ) . ': ' . wp_remote_retrieve_body( $res ) );
		veng_oh_record_api_error( wp_remote_retrieve_response_code( $res ) . ': ' . wp_remote_retrieve_body( $res ) );
		return null;
	}

	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	$text = '';
	foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
		if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
			$text = $block['text'];
			break;
		}
	}
	if ( ! preg_match( '/\{[\s\S]*\}/', $text, $m ) ) {
		veng_oh_log( 'AI yanıtından JSON çıkarılamadı: ' . mb_substr( $text, 0, 200 ) );
		return null;
	}
	$parsed = json_decode( $m[0], true );
	if ( empty( $parsed['title'] ) || empty( $parsed['content_html'] ) ) {
		return null;
	}
	// Tek, aşırı yoğun bir cümleden ibaret "makale" (kaynak çok kısaysa olabiliyor) okunurluğu
	// bozuyor — en az 2 paragraflık gerçek içerik yoksa başarısız say, ham veri yayınlanmasın.
	if ( mb_strlen( wp_strip_all_tags( $parsed['content_html'] ) ) < 300 ) {
		return null;
	}
	// Prompt "özgün yaz" diyor ama bazen kaynağı neredeyse birebir geçiyordu (ör. başlık/metin
	// kaynakla AYNIYDI) — bu teknik bir yedek kontrol, sadece talimata güvenmiyoruz.
	if ( veng_oh_too_similar( $item['title'], $parsed['title'], 85 ) || veng_oh_too_similar( $item['summary'], $parsed['content_html'], 65 ) ) {
		veng_oh_log( 'Rewrite kaynağa çok benziyor (özgün değil), taslağa düşürüldü: ' . $parsed['title'] );
		return null;
	}
	return $parsed;
}

/**
 * Tüm kaynaklar (feed'ler) sadece 'dunya'/'gundem' kategorisine işaretli — bu yüzden
 * ekonomi/spor/teknoloji/sağlık gibi diğer kategoriler hiç dolmuyordu. Başlık+özette
 * geçen anahtar kelimelere bakarak haberi gerçekte ait olduğu kategoriye yönlendirir;
 * eşleşme yoksa feed'in varsayılan kategorisinde kalır. Haber uydurmaz, sadece gerçek
 * içeriği doğru rafa koyar.
 */
function veng_oh_classify_category_slug( $title, $summary, $default_slug ) {
	$text = mb_strtolower( $title . ' ' . $summary, 'UTF-8' );
	$rules = array(
		'ekonomi'      => array( 'dolar', 'euro', 'borsa', 'enflasyon', 'faiz', 'ekonomi', 'zam', ' tl ', 'lira', 'merkez bankası', 'ihracat', 'ithalat', 'piyasa', 'asgari ücret' ),
		'spor'         => array( 'futbol', ' maç', 'süper lig', 'galatasaray', 'fenerbahçe', 'beşiktaş', 'transfer', 'şampiyon', 'basketbol', 'voleybol', 'milli takım', 'teknik direktör', 'amedspor', 'diyarbakırspor' ),
		'teknoloji'    => array( 'yapay zeka', 'teknoloji', 'akıllı telefon', 'uygulama', 'yazılım', 'siber', 'apple', 'google', 'microsoft', 'bilgisayar', 'internet sitesi' ),
		'saglik'       => array( 'sağlık bakanlığı', 'hastane', 'doktor', 'aşı', 'virüs', 'salgın', 'ilaç', 'tedavi', 'covid', 'ameliyat' ),
		'siyaset'      => array( 'meclis', 'seçim', 'cumhurbaşkanı', 'bakanı', 'parti', 'ak parti', 'chp', 'mhp', 'dem parti', 'hükümet', 'vekil', 'anayasa', 'pkk', 'terör örgütü', 'silah bırak', 'silahsızlanma', 'güvenlik kaynakları', 'milli istihbarat', ' mit ' ),
		'kultur-sanat' => array( 'sinema', 'film', 'tiyatro', 'sanat', 'müze', 'festival', 'roman', 'sergi', 'konser' ),
		'magazin'      => array( 'ünlü', 'magazin', 'evlendi', 'boşandı', 'oyuncusu', 'şarkıcı' ),
	);
	foreach ( $rules as $slug => $keywords ) {
		foreach ( $keywords as $kw ) {
			if ( false !== mb_strpos( $text, $kw ) ) {
				return $slug;
			}
		}
	}
	return $default_slug;
}

/**
 * Bir adayın günlük bölge kotası (bkz. VENG_OH_WORLD_DAILY_CAP, VENG_OH_KURDISH_DAILY_MIN)
 * için "kurdish" sayılıp sayılmayacağını İÇERİĞE bakarak belirler — sadece KAYNAĞIN
 * "Kürt kaynağı" etiketli olması yetmez. Bianet gibi genel bir kaynaktan gelen tamamen
 * alakasız bir haber (ör. İstanbul'da bina çökmesi) Kürt kotasına sayılmamalı; tersine
 * BBC gibi "dünya" etiketli bir kaynaktan gelen gerçekten Kürt bölgesiyle ilgili bir haber
 * Kürt kotasına sayılmalı. Bu yüzden içerik kontrolü kaynak etiketinden önceliklidir.
 */
function veng_oh_is_kurdish_related( $title, $summary ) {
	$text = mb_strtolower( $title . ' ' . $summary, 'UTF-8' );
	$keywords = array(
		'kürt', 'kurd', 'kürdistan', 'kurdistan', 'diyarbakır', 'mardin', 'batman',
		'şanlıurfa', ' urfa', ' van ', 'hakkari', 'şırnak', 'siirt', 'ağrı', 'muş',
		'bitlis', 'rojava', 'rojhılat', 'peşmerge', 'dem parti', 'hdp', 'pkk', 'ypg',
		'ypj', 'kobani', 'kobanê', 'erbil', 'hewler', 'hewlêr', 'qamişlo', 'süleymaniye',
		'duhok', 'behdinan', 'soranice', 'kurmanci', 'öcalan', 'ilham ahmed', 'apê',
		'amedspor', 'diyarbakırspor',
	);
	foreach ( $keywords as $kw ) {
		if ( false !== mb_strpos( $text, $kw ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Bir adayın günlük kota için bölgesini belirler: içerik Kürtlerle ilgiliyse kaynak ne
 * olursa olsun 'kurdish'; değilse ve kaynak 'world' etiketliyse 'world'; aksi halde 'other'.
 */
function veng_oh_candidate_region( $item, $feed ) {
	if ( veng_oh_is_kurdish_related( $item['title'], $item['summary'] ) ) {
		return 'kurdish';
	}
	return 'world' === ( $feed['region'] ?? '' ) ? 'world' : 'other';
}

/**
 * Amedspor/bölge kulüpleri ile ilgili spor haberi mi? (Spor olarak sınıflanan VE
 * Kürt bölgesiyle ilgili olan.) Bu adaylar günlük 30 sınırının dışında, ayrı bir
 * hakla (VENG_OH_REGIONAL_SPORTS_DAILY_CAP) değerlendirilir.
 */
function veng_oh_is_regional_sports( $item ) {
	if ( 'spor' !== veng_oh_classify_category_slug( $item['title'], $item['summary'], '' ) ) {
		return false;
	}
	return veng_oh_is_kurdish_related( $item['title'], $item['summary'] );
}

/**
 * Bazı kategoriler sitede farklı slug'la kurulmuş olabilir (ör. 'siyaset' yerine 'politika')
 * — tema menüsündeki (header.php) aday eşleşmesiyle aynı mantık. Bu olmadan, sitede kategori
 * 'politika' diye kuruluysa get_category_by_slug('siyaset') hep boş döner, sınıflandırılan
 * siyaset haberleri hiçbir kategoriye düşmeden (kategorisiz) kalırdı.
 */
function veng_oh_resolve_category_by_slug( $slug ) {
	$aliases = array(
		'siyaset' => array( 'siyaset', 'politika' ),
		'saglik'  => array( 'saglik', 'saglik-haberleri' ),
	);
	$candidates = $aliases[ $slug ] ?? array( $slug );
	foreach ( $candidates as $candidate ) {
		$cat = get_category_by_slug( $candidate );
		if ( $cat ) {
			return $cat;
		}
	}
	return null;
}

/** Tek kaynaklı eski çağrı şekli — geriye dönük uyumluluk için (acil kategori doldurma bunu kullanıyor). */
/** Aynı olayı anlatan ve yayınlanan haberin kaynağıyla birlikte ELENEN diğer kaynak linklerini 2 gün boyunca "zaten işlendi" sayar. */
function veng_oh_mark_duplicates( $members ) {
	if ( ! $members ) {
		return;
	}
	$dups = get_option( 'veng_oh_dup_links', array() );
	$dups = is_array( $dups ) ? $dups : array();
	$now  = time();
	foreach ( $dups as $l => $t ) {
		if ( $t < $now - 2 * DAY_IN_SECONDS ) {
			unset( $dups[ $l ] );
		}
	}
	foreach ( $members as $c ) {
		$dups[ $c['item']['link'] ] = $now;
	}
	update_option( 'veng_oh_dup_links', array_slice( $dups, -400, null, true ), false );
}

function veng_oh_import_item( $item, $feed ) {
	return veng_oh_import_story( array( array( 'item' => $item, 'feed' => $feed ) ) );
}

/**
 * Bir "hikâye" (aynı olayı anlatan 1 veya daha fazla kaynak) içe aktarır. Birden fazla
 * kaynak varsa yalnızca İLK (çapa) kaynak yeniden yazılır, diğerleri tekrar haberleşmesin
 * diye 2 gün boyunca "işlendi" işaretlenir (bkz. veng_oh_mark_duplicates).
 */
function veng_oh_import_story( $story ) {
	// Birden fazla kaynağı tek habere HARMANLAMAK kaldırıldı (ilgisiz haberleri karıştırma ve
	// yanlış fotoğraf riski). Hikâyenin ilk (çapa) kaynağı tek başına yeniden yazılır; aynı olayı
	// anlatan diğer üyeler yalnızca tekrar haberleşmesin diye işaretlenir.
	$dups  = array_slice( $story, 1 );
	$story = array( $story[0] );

	foreach ( $story as $c ) {
		if ( veng_oh_already_imported( $c['item']['link'] ) ) {
			return false;
		}
	}

	// Günde az haber yazıldığı için her haberin sayfası çekilir: tam metin yeniden yazmaya kaynak olur.
	foreach ( $story as &$c ) {
		$og = veng_oh_fetch_og_meta( $c['item']['link'] );
		if ( empty( $c['item']['summary'] ) ) {
			$c['item']['summary'] = $og['summary'];
		}
		if ( empty( $c['item']['image'] ) ) {
			$c['item']['image'] = $og['image'];
		}
		$c['item']['body'] = $og['body'] ?? '';
	}
	unset( $c );

	$primary = $story[0];
	$combined_text = implode( ' ', array_map( function ( $c ) { return $c['item']['title'] . ' ' . $c['item']['summary']; }, $story ) );
	$category_slug = veng_oh_classify_category_slug( $primary['item']['title'], $combined_text, $primary['feed']['category'] );
	$category = veng_oh_resolve_category_by_slug( $category_slug );

	$title = $primary['item']['title'];
	$excerpt = mb_substr( $primary['item']['summary'], 0, 300 );
	$body_html = '<p>' . esc_html( $excerpt ) . '</p>';

	$sources_label = implode( ', ', array_unique( array_map( function ( $c ) { return $c['feed']['source']; }, $story ) ) );

	$draft = veng_oh_editorial_rewrite( $primary['item'], $primary['feed']['source'] );
	if ( $draft ) {
		$title = veng_oh_fix_terminology( $draft['title'] );
		$excerpt = mb_substr( veng_oh_fix_terminology( $draft['summary'] ?: $excerpt ), 0, 300 );
		$body_html = veng_oh_fix_terminology( $draft['content_html'] );
	}

	$attribution = '<p><em>Güncel Haber Kaynak: ' . esc_html( $sources_label ) . '</em></p>';

	// Yeniden yazma başarısız olduysa (API hatası vb.) ham/kırpılmış kaynak
	// metni (ör. sadece fotoğraf altyazısı) canlıya çıkmasın — otomatik yayın açık olsa
	// bile taslak kalır, editör elle kontrol edip yayınlar.
	$status = ( $draft && get_option( 'veng_oh_auto_publish', '1' ) === '1' ) ? 'publish' : 'draft';
	if ( ! $draft ) {
		veng_oh_log( 'Yeniden yazma başarısız, ham içerikle TASLAK olarak eklendi (yayınlanmadı): ' . $title );
	}

	$post_id = wp_insert_post( array(
		'post_type'     => 'post',
		'post_title'    => wp_strip_all_tags( $title ),
		'post_excerpt'  => wp_strip_all_tags( $excerpt ),
		'post_content'  => $body_html . "\n" . $attribution,
		'post_status'   => $status,
		'post_category' => $category ? array( $category->term_id ) : array(),
	), true );

	if ( is_wp_error( $post_id ) ) {
		veng_oh_log( 'wp_insert_post hata: ' . $post_id->get_error_message() );
		return false;
	}

	foreach ( $story as $c ) {
		add_post_meta( $post_id, '_veng_source_url', $c['item']['link'] );
	}
	update_post_meta( $post_id, '_veng_source_name', $sources_label );
	veng_oh_mark_duplicates( $dups );
	if ( $draft ) {
		update_post_meta( $post_id, '_veng_rewritten', 1 );
	}

	$image = '';
	foreach ( $story as $c ) {
		if ( ! empty( $c['item']['image'] ) ) {
			$image = $c['item']['image'];
			break;
		}
	}
	if ( $image ) {
		veng_oh_set_featured_image( $post_id, $image, wp_strip_all_tags( $title ) );
	}

	return $post_id;
}

/**
 * Eski yazılardaki "terörsüz Türkiye" ifadelerini toplu ama ARKA PLANDA (wp-cron) düzeltir:
 * her turda en fazla 100 yazı, ID imleciyle ilerler (sonsuz döngü olmaz), sadece başlık,
 * özet ve içerikte o ifadeyi değiştirir, başka hiçbir şeye dokunmaz. Bitince bayrak set edilir.
 */
function veng_oh_run_terms_cleanup() {
	global $wpdb;
	$cursor = (int) get_option( 'veng_oh_terms_cursor', 0 );
	$like   = '%terörsüz%türkiye%';
	$rows   = $wpdb->get_results( $wpdb->prepare(
		"SELECT ID, post_title, post_excerpt, post_content FROM {$wpdb->posts}
		 WHERE ID > %d AND post_type IN ('post','makale') AND post_status IN ('publish','draft','pending','future')
		 AND ( post_title LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s )
		 ORDER BY ID ASC LIMIT 100",
		$cursor, $like, $like, $like
	) );
	$changed = 0;
	foreach ( $rows as $r ) {
		$new = array(
			'post_title'   => veng_oh_fix_terminology( $r->post_title ),
			'post_excerpt' => veng_oh_fix_terminology( $r->post_excerpt ),
			'post_content' => veng_oh_fix_terminology( $r->post_content ),
		);
		if ( $new['post_title'] !== $r->post_title || $new['post_excerpt'] !== $r->post_excerpt || $new['post_content'] !== $r->post_content ) {
			$wpdb->update( $wpdb->posts, $new, array( 'ID' => $r->ID ) );
			clean_post_cache( $r->ID );
			$changed++;
		}
		$cursor = (int) $r->ID;
	}
	update_option( 'veng_oh_terms_cursor', $cursor, false );
	update_option( 'veng_oh_terms_changed', (int) get_option( 'veng_oh_terms_changed', 0 ) + $changed, false );
	if ( $changed && function_exists( 'veng_cache_clear' ) ) {
		veng_cache_clear();
	}
	if ( count( $rows ) >= 100 ) {
		wp_schedule_single_event( time() + 60, 'veng_oh_terms_cleanup_event' );
	} else {
		update_option( 'veng_oh_terms_done', '1' );
	}
}
add_action( 'veng_oh_terms_cleanup_event', 'veng_oh_run_terms_cleanup' );

function veng_oh_maybe_schedule_terms_cleanup() {
	if ( '1' !== get_option( 'veng_oh_terms_done' ) && ! wp_next_scheduled( 'veng_oh_terms_cleanup_event' ) ) {
		wp_schedule_single_event( time() + 30, 'veng_oh_terms_cleanup_event' );
	}
}
add_action( 'init', 'veng_oh_maybe_schedule_terms_cleanup' );

/**
 * API kredisi/anahtarı bitince yeniden yazma başarısız olur ve haber ham özetle TASLAK kalır.
 * Bu araç o taslakları (kaynak linki olan, belirli tarihten sonra, daha önce yeniden yazılmamış)
 * Claude ile yeniden yazıp yayınlar. Arka planda (wp-cron) tur başına 3 haber; her yazı en fazla
 * 2 kez denenir; API hatasında durur (boş yere kredi/zaman harcamasın).
 */
define( 'VENG_OH_REPAIR_SINCE', '2026-11-24 00:00:00' );

function veng_oh_repair_candidates_sql( $limit, $count_only = false ) {
	global $wpdb;
	$select = $count_only ? 'COUNT(DISTINCT p.ID)' : 'DISTINCT p.ID';
	$sql    = "SELECT {$select} FROM {$wpdb->posts} p
		INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_veng_source_url'
		LEFT JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_veng_rewritten'
		LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_veng_repair_tries'
		WHERE p.post_type = 'post' AND p.post_status IN ('draft','pending') AND p.post_date >= %s
		AND r.post_id IS NULL AND ( t.meta_value IS NULL OR CAST(t.meta_value AS UNSIGNED) < 2 )";
	if ( $count_only ) {
		return $wpdb->prepare( $sql, VENG_OH_REPAIR_SINCE );
	}
	return $wpdb->prepare( $sql . ' ORDER BY p.ID ASC LIMIT %d', VENG_OH_REPAIR_SINCE, $limit );
}

function veng_oh_repair_count() {
	global $wpdb;
	return (int) $wpdb->get_var( veng_oh_repair_candidates_sql( 0, true ) );
}

function veng_oh_repair_one( $post_id ) {
	$post   = get_post( $post_id );
	$link   = get_post_meta( $post_id, '_veng_source_url', true );
	$source = (string) get_post_meta( $post_id, '_veng_source_name', true );
	if ( ! $post || ! $link ) {
		return false;
	}
	$og      = veng_oh_fetch_og_meta( $link );
	$summary = $og['summary'] ? $og['summary'] : (string) $post->post_excerpt;
	$draft   = veng_oh_editorial_rewrite( array( 'title' => $post->post_title, 'summary' => $summary, 'body' => $og['body'] ?? '', 'link' => $link, 'image' => '' ), $source );
	if ( ! $draft ) {
		return false;
	}
	$title   = veng_oh_fix_terminology( $draft['title'] );
	$excerpt = mb_substr( veng_oh_fix_terminology( $draft['summary'] ? $draft['summary'] : $summary ), 0, 300 );
	$body    = veng_oh_fix_terminology( $draft['content_html'] );
	$res     = wp_update_post( array(
		'ID'           => $post_id,
		// Taslağın tarihi yayınlanırken "şimdi"ye kaymasın (WP, post_date_gmt boşsa tarihi sıfırlar).
		'edit_date'     => true, // yoksa WP, taslak yayınlanırken tarihi yine "şimdi"ye çeker
		'post_date'     => $post->post_date,
		'post_date_gmt' => get_gmt_from_date( $post->post_date ),
		'post_title'   => wp_strip_all_tags( $title ),
		'post_excerpt' => wp_strip_all_tags( $excerpt ),
		'post_content' => $body . "\n" . '<p><em>Güncel Haber Kaynak: ' . esc_html( $source ) . '</em></p>',
		'post_status'  => get_option( 'veng_oh_auto_publish', '1' ) === '1' ? 'publish' : 'draft',
	), true );
	if ( is_wp_error( $res ) ) {
		return false;
	}
	update_post_meta( $post_id, '_veng_rewritten', 1 );
	return true;
}

function veng_oh_run_repair() {
	if ( get_transient( 'veng_oh_repair_running' ) ) {
		return;
	}
	set_transient( 'veng_oh_repair_running', 1, 5 * MINUTE_IN_SECONDS );
	try {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		$stats = get_option( 'veng_oh_repair_stats', array( 'done' => 0, 'failed' => 0, 'note' => '' ) );
		if ( ! veng_oh_claude_available() ) {
			$stats['note'] = 'API anahtarı yok.';
			update_option( 'veng_oh_repair_stats', $stats, false );
			return;
		}
		if ( veng_oh_budget_exceeded() ) {
			$stats['note'] = 'Aylık bütçe dolu, durdu.';
			update_option( 'veng_oh_repair_stats', $stats, false );
			return;
		}
		// Eski (bayat) API hatası kaydı yanlışlıkla durdurmasın; yeni hata olursa çağrı yeniden yazar.
		delete_option( 'veng_oh_last_api_error' );
		// Bir sonraki turu İŞE BAŞLAMADAN planla: bu tur zaman aşımı/fatal ile ölse bile zincir kopmaz.
		wp_schedule_single_event( time() + 60, 'veng_oh_repair_event' );
		$delay = 20;
		foreach ( $GLOBALS['wpdb']->get_col( veng_oh_repair_candidates_sql( 2 ) ) as $id ) {
			if ( veng_oh_repair_one( (int) $id ) ) {
				$stats['done']++;
				$stats['note'] = '';
				continue;
			}
			$err = get_option( 'veng_oh_last_api_error' );
			if ( $err ) {
				$reason = (string) ( $err['reason'] ?? '' );
				// Kalıcı hata (anahtar/kredi): dur. Geçici hata (429/5xx/zaman aşımı): 5 dk bekleyip devam.
				if ( preg_match( '/^(401|403)|credit|billing|invalid x-api-key/i', $reason ) ) {
					$stats['note'] = 'API hatası, durdu: ' . mb_substr( $reason, 0, 120 );
					update_option( 'veng_oh_repair_stats', $stats, false );
					update_option( 'veng_oh_repair_active', 0 );
					wp_clear_scheduled_hook( 'veng_oh_repair_event' );
					return;
				}
				$stats['note'] = 'Geçici API hatası, 5 dk sonra devam: ' . mb_substr( $reason, 0, 100 );
				$delay         = 300;
				break; // haberin deneme hakkı yanmasın
			}
			// Yazım doğrulaması geçemedi (çok benzer/çok kısa): bu haberin deneme hakkı bir azalır.
			$stats['failed']++;
			update_post_meta( $id, '_veng_repair_tries', (int) get_post_meta( $id, '_veng_repair_tries', true ) + 1 );
		}
		update_option( 'veng_oh_repair_stats', $stats, false );
		delete_transient( 'veng_oh_admin_stats' );
		wp_clear_scheduled_hook( 'veng_oh_repair_event' );
		if ( veng_oh_repair_count() > 0 ) {
			wp_schedule_single_event( time() + $delay, 'veng_oh_repair_event' );
		} else {
			update_option( 'veng_oh_repair_active', 0 );
		}
	} finally {
		delete_transient( 'veng_oh_repair_running' );
	}
}
add_action( 'veng_oh_repair_event', 'veng_oh_run_repair' );

/** Kendi kendini onarma: onarım aktif ama planlı tur yoksa (zincir koptuysa) yeniden planlar. Sorgu yok, sadece option/cron okuması. */
function veng_oh_repair_watchdog() {
	if ( get_option( 'veng_oh_repair_active' ) && ! wp_next_scheduled( 'veng_oh_repair_event' ) && ! get_transient( 'veng_oh_repair_running' ) ) {
		wp_schedule_single_event( time() + 15, 'veng_oh_repair_event' );
	}
}
add_action( 'init', 'veng_oh_repair_watchdog' );

/** Feed'deki görsel URL'ini indirip kapak görseli olarak ayarlar; başarısız olursa sessizce geçilir. */
/** .jfif WP'nin varsayılan izinli mime listesinde yok — media_sideload_image() bu yüzden reddediyordu. */
function veng_oh_allow_jfif_mime( $mimes ) {
	$mimes['jfif'] = 'image/jpeg';
	return $mimes;
}

function veng_oh_set_featured_image( $post_id, $image_url, $title ) {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	add_filter( 'upload_mimes', 'veng_oh_allow_jfif_mime' );
	$attachment_id = media_sideload_image( $image_url, $post_id, $title, 'id' );
	remove_filter( 'upload_mimes', 'veng_oh_allow_jfif_mime' );

	if ( is_wp_error( $attachment_id ) ) {
		veng_oh_log( 'Görsel indirilemedi (' . $image_url . '): ' . $attachment_id->get_error_message() );
		return;
	}
	// media_sideload_image()'ın $desc parametresi ek başlığı ayarlar ama _wp_attachment_image_alt
	// meta'sını YAZMIYOR — bu yüzden the_post_thumbnail() görsellerde alt="" boş çıkıyordu.
	update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $title ) );
	// Görsel sıkıştırma bu eklentide değil, SEO Denetim eklentisinde yaşıyor (aktifse burayı dinler).
	do_action( 'veng_image_sideloaded', $attachment_id );
	set_post_thumbnail( $post_id, $attachment_id );
}

/** Eski "Bu haber ... kaynağından derlenerek ... habere git" linkli kaynak notunu sade "Güncel Haber Kaynak: X" ile değiştirir. */
function veng_oh_backfill_attribution() {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}
	$fixed = 0;
	$posts = get_posts( array(
		'post_type'      => array( 'post', 'makale' ),
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'meta_key'       => '_veng_source_name',
		'fields'         => 'ids',
	) );
	foreach ( $posts as $post_id ) {
		$content = get_post_field( 'post_content', $post_id );
		if ( false === strpos( $content, 'habere git' ) ) {
			continue;
		}
		$source = get_post_meta( $post_id, '_veng_source_name', true );
		$new_content = preg_replace(
			'/<p><em>Bu haber[\s\S]*?<\/em><\/p>/u',
			'<p><em>Güncel Haber Kaynak: ' . esc_html( $source ) . '</em></p>',
			$content
		);
		if ( $new_content !== $content ) {
			wp_update_post( array( 'ID' => $post_id, 'post_content' => $new_content ) );
			$fixed++;
		}
	}
	return $fixed;
}

function veng_oh_log( $msg ) {
	error_log( '[VengOtoHaber] ' . $msg );
}

/**
 * Claude API çağrısı başarısız olduğunda sebebi admin sayfasında (Durum altında) görünür
 * kılar — öncesinde sadece sunucunun PHP error_log'una yazılıyordu, kullanıcı FTP/panel
 * olmadan asla göremiyordu. Taslağa düşen haberlerin gerçek sebebini (ör. "401: geçersiz
 * key", "429: kota bitti") buradan teşhis etmek için.
 */
function veng_oh_record_api_error( $reason ) {
	update_option( 'veng_oh_last_api_error', array(
		'time'   => current_time( 'mysql' ),
		'reason' => mb_substr( $reason, 0, 300 ),
	) );
}

/**
 * Rewrite kaynak metni neredeyse birebir kopyalayıp geçtiyse (ör. "Amedsporlu Futbolcu Gol
 * Krallığından Oldu" haberinde başlık/metin kaynakla AYNIYDI) bunu yakalar — sadece prompt
 * talimatına güvenmek yetmiyordu. $threshold yüzde benzerlik eşiği (0-100).
 */
function veng_oh_too_similar( $a, $b, $threshold ) {
	$a = mb_strtolower( trim( wp_strip_all_tags( $a ) ), 'UTF-8' );
	$b = mb_strtolower( trim( wp_strip_all_tags( $b ) ), 'UTF-8' );
	if ( '' === $a || '' === $b ) {
		return false;
	}
	similar_text( $a, $b, $percent );
	return $percent >= $threshold;
}

/**
 * Günlük içe aktarım sayacı: sunucuyu yormamak için bir günde en fazla VENG_OH_DAILY_CAP
 * haber eklenir. Ayrıca bölge bazlı (kurdish/world/other) sayaçlar da tutulur — dünya
 * kaynakları için sert tavan, Kürt kaynakları için asgari hedef uygulanabilsin diye
 * (bkz. veng_oh_run_import). Tarih değişince otomatik sıfırlanır.
 */
function veng_oh_get_daily_count() {
	$data = get_option( 'veng_oh_daily_count' );
	$today = current_time( 'Y-m-d' );
	if ( ! is_array( $data ) || ( $data['date'] ?? '' ) !== $today ) {
		return array( 'date' => $today, 'count' => 0, 'kurdish' => 0, 'world' => 0, 'other' => 0, 'bolge_spor' => 0, 'sources' => array() );
	}
	// Bugünden önce eklenen kayıtlarda bölge/kaynak alanları olmayabilir.
	$data['kurdish']    = $data['kurdish'] ?? 0;
	$data['world']      = $data['world'] ?? 0;
	$data['other']      = $data['other'] ?? 0;
	$data['bolge_spor'] = $data['bolge_spor'] ?? 0;
	$data['sources']    = $data['sources'] ?? array();
	return $data;
}

/**
 * Eşzamanlı (üst üste gelen site ziyareti / cron tetiklemesi) çağrılar aynı anda feed
 * çekip Claude'a istek atmaya başlarsa, her biri onlarca saniye PHP-FPM worker'ı ve
 * DB bağlantısı işgal ediyor — birkaçı üst üste gelince worker havuzu tükenip TÜM site
 * (ana sayfa dahil) Cloudflare 520 vermeye başlıyordu. Basit transient kilidi: bir
 * tarama sürerken yenisi hemen 0 dönüp çıkar, beklemez/kuyruğa girmez. Kilit en fazla
 * 5 dk tutulur — gerçek bir tarama bundan uzun sürmemeli, süren kilitlenip kalırsa
 * kendi kendine açılır.
 */
function veng_oh_run_import() {
	if ( get_transient( 'veng_oh_import_running' ) ) {
		return 0;
	}
	set_transient( 'veng_oh_import_running', 1, 5 * MINUTE_IN_SECONDS );
	try {
		return veng_oh_run_import_locked();
	} finally {
		delete_transient( 'veng_oh_import_running' );
	}
}

function veng_oh_run_import_locked() {
	// Arka planda (wp-cron) çalışıyor, kullanıcı sayfası bloklamıyor — yavaş kaynaklar
	// toplamda 30sn'yi geçince PHP'nin varsayılan max_execution_time'ı tüm importu
	// fatal ile öldürüp kalan kaynakları hiç denemeden bırakıyordu.
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}

	$hour = (int) current_time( 'G' );
	if ( $hour < VENG_OH_ACTIVE_HOUR_START || $hour >= VENG_OH_ACTIVE_HOUR_END ) {
		update_option( 'veng_oh_last_run', array(
			'time'    => current_time( 'mysql' ),
			'created' => 0,
			'lines'   => array( 'Çalışma saatleri dışında (06:00–22:00), tarama atlandı.' ),
		) );
		return 0;
	}

	// Aylık Claude bütçesi dolduysa HİÇBİR şey yapma: Claude'suz devam etmek haberleri ham
	// özetle yayınlamak demek (özgün değil), o yüzden üretim ay sonuna kadar durur.
	if ( veng_oh_budget_exceeded() ) {
		update_option( 'veng_oh_last_run', array(
			'time'    => current_time( 'mysql' ),
			'created' => 0,
			'lines'   => array( 'Aylık Claude bütçesi doldu ($' . number_format( veng_oh_monthly_budget(), 2 ) . '), tarama atlandı. Ayarlardan bütçeyi artırabilirsin.' ),
		) );
		return 0;
	}

	$items_per_feed = 5;
	$lines = array();
	$daily = veng_oh_get_daily_count();

	// 1. Aşama: tüm kaynaklardan henüz eklenmemiş aday haberleri topla (hiçbirini
	// henüz yazmadan) — böylece hangisinin önemli olduğuna, sadece ilk bulunana
	// değil, tüm adaylara bakarak karar verilebilir.
	$candidates  = array();
	$feed_errors = array();
	foreach ( veng_oh_feeds() as $feed ) {
		$res = wp_remote_get( $feed['url'], array(
			'timeout'    => $feed['timeout'] ?? 8, // 24 kaynak sırayla çekiliyor; yavaş/ölü kaynaklar tek taramayı dakikalarca uzatıp worker'ı tıkamasın diye düşürüldü.
			'user-agent' => $feed['user_agent'] ?? 'Mozilla/5.0 (compatible; VengHaberBot/1.0; +https://venghaber.com)',
			'sslverify'  => $feed['sslverify'] ?? true,
		) );
		if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
			$lines[] = $feed['source'] . '/' . $feed['category'] . ': alınamadı';
			$feed_errors[ $feed['source'] ] = is_wp_error( $res ) ? mb_substr( $res->get_error_message(), 0, 120 ) : 'HTTP ' . wp_remote_retrieve_response_code( $res );
			continue;
		}
		$type = $feed['type'] ?? 'rss';
		$parser = 'veng_oh_parse_feed';
		if ( 'newssitemap' === $type ) {
			$parser = 'veng_oh_parse_newssitemap';
		} elseif ( 'rudaw_embedded' === $type ) {
			$parser = 'veng_oh_parse_rudaw_embedded';
		} elseif ( 'mezopotamya_embedded' === $type ) {
			$parser = 'veng_oh_parse_mezopotamya';
		} elseif ( 'channel8_sitemap' === $type ) {
			$parser = 'veng_oh_parse_channel8_sitemap';
		}
		$items = array_slice( $parser( wp_remote_retrieve_body( $res ) ), 0, $items_per_feed );
		$feed_candidates = 0;
		foreach ( $items as $item ) {
			if ( veng_oh_already_imported( $item['link'] ) ) {
				continue;
			}
			$candidates[] = array( 'item' => $item, 'feed' => $feed );
			$feed_candidates++;
		}
		$lines[] = $feed['source'] . '/' . $feed['category'] . ': ' . $feed_candidates . ' aday';
	}

	$slots = min( VENG_OH_RUN_CAP, VENG_OH_DAILY_CAP - $daily['count'] );

	// Dünya kaynaklarından günlük tavana (VENG_OH_WORLD_DAILY_CAP) ulaşıldıysa, içeriği
	// gerçekten Kürtlerle ilgili OLMAYAN "world" adayları bu turda hiç değerlendirmeye
	// alınmaz — sert sınır. (İçerik Kürtlerle ilgiliyse kaynak "dünya" olsa da elenmez,
	// çünkü o zaten Kürt kotasına sayılır.)
	if ( $daily['world'] >= VENG_OH_WORLD_DAILY_CAP ) {
		$candidates = array_values( array_filter( $candidates, function ( $c ) {
			return 'world' !== veng_oh_candidate_region( $c['item'], $c['feed'] );
		} ) );
	}

	// ÖNCELİK 0: Amedspor/bölge kulüpleri spor haberleri günlük 30 sınırının DIŞINDA,
	// ayrı bir hakla (VENG_OH_REGIONAL_SPORTS_DAILY_CAP) değerlendirilir — ana günlük
	// sınıra ($slots<=0) ulaşılmış olsa bile bu kısım çalışmaya devam eder.
	$regional_sports_stories = array();
	$regional_sports_remaining = VENG_OH_REGIONAL_SPORTS_DAILY_CAP - ( $daily['bolge_spor'] ?? 0 );
	if ( $regional_sports_remaining > 0 ) {
		$regional_sports_run_slots = min( VENG_OH_RUN_CAP, $regional_sports_remaining );
		$regional_sports_candidates = array_values( array_filter( $candidates, function ( $c ) {
			return veng_oh_is_regional_sports( $c['item'] );
		} ) );
		if ( $regional_sports_candidates ) {
			$regional_sports_stories = veng_oh_group_and_pick_stories( $regional_sports_candidates, $regional_sports_run_slots );
			$used_links = array();
			foreach ( $regional_sports_stories as $rs_story ) {
				foreach ( $rs_story as $c ) {
					$used_links[] = $c['item']['link'];
				}
			}
			$candidates = array_values( array_filter( $candidates, function ( $c ) use ( $used_links ) {
				return ! in_array( $c['item']['link'], $used_links, true );
			} ) );
		}
	}

	if ( $slots <= 0 && empty( $regional_sports_stories ) ) {
		$lines[] = 'Günlük sınıra (' . VENG_OH_DAILY_CAP . ') ve bölge spor ek sınırına (' . VENG_OH_REGIONAL_SPORTS_DAILY_CAP . ') ulaşıldı, bu çalışmada haber eklenmedi.';
		update_option( 'veng_oh_last_run', array( 'time' => current_time( 'mysql' ), 'created' => 0, 'lines' => $lines ) );
		return 0;
	}

	$stories = array();
	if ( $slots > 0 ) {

	// 2. Aşama (öncelik 1): VENG_OH_SOURCE_DAILY_MINS'te adı geçen kaynaklardan henüz
	// günlük asgariye ulaşmamış olanlar varsa, adayı olduğu sürece HER ŞEYDEN ÖNCE o
	// kaynaktan bir haber seçilir. Bölge bazlı (Kürt/dünya) hedef zaten tutturulmuş olsa
	// bile, belirli bir kaynak (ör. Mezopotamya Ajansı) diğer kaynaklarla rekabette
	// sürekli kaybedip hiç seçilmeyebiliyordu — bu, o riski ortadan kaldırır.
	foreach ( VENG_OH_SOURCE_DAILY_MINS as $src_name => $src_min ) {
		if ( count( $stories ) >= $slots ) {
			break;
		}
		if ( ( $daily['sources'][ $src_name ] ?? 0 ) >= $src_min ) {
			continue;
		}
		$src_candidates = array_values( array_filter( $candidates, function ( $c ) use ( $src_name ) {
			return $c['feed']['source'] === $src_name;
		} ) );
		if ( empty( $src_candidates ) ) {
			continue;
		}
		$picked = veng_oh_group_and_pick_stories( $src_candidates, 1 );
		if ( empty( $picked ) ) {
			continue;
		}
		$stories[] = $picked[0];
		$used_links = array_map( function ( $c ) { return $c['item']['link']; }, $picked[0] );
		$candidates = array_values( array_filter( $candidates, function ( $c ) use ( $used_links ) {
			return ! in_array( $c['item']['link'], $used_links, true );
		} ) );
	}

	// 3. Aşama (öncelik 2): kalan boşluk, farklı kaynaklardan gelen ama aynı olayı anlatan
	// adayları tek "hikâye"de toplayarak (bkz. veng_oh_group_and_pick_stories) doldurulur.
	// Kürtlerle ilgili (içerik bazlı, kaynak fark etmez) adayların günlük asgari hedefe
	// (VENG_OH_KURDISH_DAILY_MIN) henüz ulaşmadıysa ve böyle aday varsa, önce SADECE
	// onlardan seçilir; kalan boşluk geri kalan adaylardan doldurulur.
	$remaining_slots = $slots - count( $stories );
	if ( $remaining_slots > 0 ) {
		if ( $daily['kurdish'] < VENG_OH_KURDISH_DAILY_MIN ) {
			$kurdish_candidates = array_values( array_filter( $candidates, function ( $c ) {
				return 'kurdish' === veng_oh_candidate_region( $c['item'], $c['feed'] );
			} ) );
			$other_candidates = array_values( array_filter( $candidates, function ( $c ) {
				return 'kurdish' !== veng_oh_candidate_region( $c['item'], $c['feed'] );
			} ) );
			$fill = $kurdish_candidates ? veng_oh_group_and_pick_stories( $kurdish_candidates, $remaining_slots ) : array();
			$fill_remaining = $remaining_slots - count( $fill );
			if ( $fill_remaining > 0 && $other_candidates ) {
				$fill = array_merge( $fill, veng_oh_group_and_pick_stories( $other_candidates, $fill_remaining ) );
			}
		} else {
			$fill = veng_oh_group_and_pick_stories( $candidates, $remaining_slots );
		}
		$stories = array_merge( $stories, $fill );
	}

	} // if ( $slots > 0 )

	$created = 0;
	foreach ( $stories as $story ) {
		if ( veng_oh_import_story( $story ) ) {
			$created++;
			$daily['count']++;
			$story_region = veng_oh_candidate_region( $story[0]['item'], $story[0]['feed'] );
			$daily[ $story_region ] = ( $daily[ $story_region ] ?? 0 ) + 1;
			$sources = array_unique( array_map( function ( $c ) { return $c['feed']['source']; }, $story ) );
			foreach ( $sources as $src ) {
				$daily['sources'][ $src ] = ( $daily['sources'][ $src ] ?? 0 ) + 1;
			}
			$lines[] = 'Seçildi (' . count( $story ) . ' kaynak: ' . implode( ', ', $sources ) . '): ' . mb_substr( $story[0]['item']['title'], 0, 80 );
		}
	}

	// Bölge spor "bonus" hikayeleri: ayrı sayaçla (bolge_spor) izlenir, ana 30 sınırına
	// ($daily['count']) veya Kürt/dünya bölge hedeflerine HİÇ dahil edilmez — kaynak
	// bazlı günlük sayaca (gösterim amaçlı) yine de eklenir.
	foreach ( $regional_sports_stories as $story ) {
		if ( veng_oh_import_story( $story ) ) {
			$created++;
			$daily['bolge_spor'] = ( $daily['bolge_spor'] ?? 0 ) + 1;
			$sources = array_unique( array_map( function ( $c ) { return $c['feed']['source']; }, $story ) );
			foreach ( $sources as $src ) {
				$daily['sources'][ $src ] = ( $daily['sources'][ $src ] ?? 0 ) + 1;
			}
			$lines[] = 'Seçildi (bölge spor, ' . count( $story ) . ' kaynak: ' . implode( ', ', $sources ) . '): ' . mb_substr( $story[0]['item']['title'], 0, 80 );
		}
	}

	update_option( 'veng_oh_daily_count', $daily );
	update_option( 'veng_oh_feed_errors', $feed_errors, false );

	update_option( 'veng_oh_last_run', array(
		'time'    => current_time( 'mysql' ),
		'created' => $created,
		'lines'   => $lines,
	) );

	return $created;
}
add_action( 'veng_oh_import_event', 'veng_oh_run_import' );

/**
 * Aday haber listesini "hikâye"lere gruplar — farklı kaynaklardan gelen ama aynı
 * olayı/konuyu anlatan adaylar aynı grupta toplanır (tek Anthropic çağrısı: hem
 * gruplama hem editöryel önem sıralaması bir arada). Sonucun her elemanı bir hikâye
 * (1+ aday) olup veng_oh_import_story() ile tek haber olarak yazılır — böylece aynı
 * konu kaynak sayısı kadar değil TEK kez haberleşir. API anahtarı yoksa, yanıt
 * ayrıştırılamazsa veya aday sayısı 1 ise, her aday kendi tek-kaynaklı hikâyesi olur
 * (akışı asla kesmez).
 */
function veng_oh_group_and_pick_stories( $candidates, $limit ) {
	$fallback = array_map( function ( $c ) { return array( $c ); }, array_slice( $candidates, 0, $limit ) );

	if ( count( $candidates ) <= 1 ) {
		return array_map( function ( $c ) { return array( $c ); }, $candidates );
	}

	if ( ! veng_oh_claude_available() ) {
		return $fallback;
	}

	$list = '';
	foreach ( $candidates as $i => $c ) {
		$list .= ( $i + 1 ) . ') [' . $c['feed']['source'] . '] ' . $c['item']['title'];
		if ( ! empty( $c['item']['summary'] ) ) {
			$list .= ' — ' . mb_substr( $c['item']['summary'], 0, 100 );
		}
		$list .= "\n";
	}

	// Günde az (15) haber yayınlandığı için SEÇİCİ olunur: günün ilk birkaç haberinden sonra, yeterince
	// önemli aday yoksa model boş liste dönebilir (o saat haber eklenmez).
	$daily_now   = veng_oh_get_daily_count();
	$allow_empty = (int) $daily_now['count'] >= 4;
	$bar = $allow_empty
		? "SEÇİCİ OL: Bu site günde sadece ~15 haber yayınlıyor. Yalnızca gerçekten haber değeri yüksek olanları seç (can kaybı/yaralanma, önemli siyasi/yargısal gelişme, bölgeyi ve Kürtleri doğrudan ilgilendiren somut olay, büyük afet, önemli sonuç/başarı). Rutin duyuru, kutlama, basın açıklaması, tekrar eden/az bilgi içeren, magazin ve düşük değerli haberleri seçme. Yeterince önemli aday yoksa {$limit} grubu doldurmaya ZORLAMA; az seç veya hiç seçme (boş dizi).\n"
		: '';
	$prompt = "Aşağıda bu saat içinde yayına aday " . count( $candidates ) . " haber başlığı var. Farklı kaynaklardan gelen ama AYNI olayı/konuyu anlatan başlıkları aynı grupta topla (ör. 3 farklı kaynak aynı saldırıyı/açıklamayı farklı başlıklarla veriyorsa bunlar bir grup). Konusu farklı olanları tek başına kendi grubunda bırak. ÖNEMLİ: Bir gruba SADECE aynı somut olayı/açıklamayı anlatanlar girer; aynı geniş başlık altında olsalar bile (ör. hepsi 'çözüm süreci' ile ilgili) farklı olaylar, farklı kişilerin açıklamaları ya da farklı yerlerde yaşananlar AYRI gruptadır. Emin değilsen ayrı bırak. Bir grupta en fazla 3 başlık olsun.\n\n"
		. "Sonra grupları editöryel önceliğe göre sırala ve en öncelikli {$limit} grubu seç.\n"
		. $bar
		. "Öncelik ver (yüksekten düşüğe):\n"
		. "1) Kürt coğrafyasını (Diyarbakır, Mardin, Batman, Urfa/Şanlıurfa, Van, Hakkari, Şırnak, Siirt, Ağrı, Muş, Bitlis gibi doğu/güneydoğu illeri) ve Kürtlerle ilgili HER konudaki haberler (siyaset, kültür-sanat, toplum, ekonomi, SPOR dahil — özellikle Amedspor ve bölge kulüpleri maç/transfer haberleri de buraya girer, rutin spor sayılmaz) — bu sitenin ana odağı, bunlara geniş yer ver. AMA il bazlı yerel kaynaklardan (Van Haber Merkezi, Wan Haber, Mardin GZT, Mardin Haber, Şanlıurfa Gazetesi, Batman Burada, Batman Pusula, Çolemêrg Haber, Şırnak Haber73, Siirt'te Sonsöz, Ağrı04Haber, Haber49, Bitlis Haber13) gelen haberlerde ÖNEMLİ/GERÇEK haber ile BASİT/RUTİN duyuruyu ayır: can kaybı, yaralanma, trafik kazası, doğal afet (sel, fırtına, deprem vb.), önemli bir maç/turnuva SONUCU (galibiyet/final/şampiyonluk gibi somut başarı) önceliklidir; sadece 'katıldı', 'temsil ediyor', 'başarı diledi', kutlama/duyuru mesajı türünden, haber değeri düşük, ana akımın her gün yayınladığı türden basit anonsları SEÇME — bu site ana akım yerel basın gibi her küçük duyuruyu haberleştirmez.\n"
		. "2) Dünya gündemini doğrudan ilgilendiren önemli gelişmeler (uluslararası siyaset, savaş/çatışma, büyük afet, dünya kültür-sanatı).\n"
		. "3) Bölge fark etmeksizin ÇOK önemli gelişmeler: can kaybı/yaralanma, patlama/saldırı/afet, geniş kitleyi etkileyen kritik resmi karar/açıklama (yargı, ekonomi, seçim, güvenlik).\n"
		. "Düşük öncelik ver: Türkiye geneliyle ilgili ama yukarıdaki 3. maddeye girmeyen sıradan/rutin iç haberler (ana akım medyada her gün çıkan türden, bölgeyle/Kürtlerle doğrudan ilgisi olmayan) — bu site ana akım Türkiye medyası gibi davranmasın, Türkiye haberlerine sadece gerçekten önemliyse yer versin. Galatasaray/Fenerbahçe/Beşiktaş gibi büyük şehir kulüplerinin rutin spor sonucu, magazin, tekrar eden/az bilgi içeren haberler de düşük öncelikli (Amedspor/bölge kulüpleri bunun dışında, madde 1'de). 'Türkiye'yi temsil ediyor', milli forma/bayrak vurgulu, katılım-düzeyinde (henüz sonuç/başarı yok) spor haberleri de düşük öncelikli.\n\n"
		. "Kaynak dağılımı: elinde yeterli aday varsa, seçtiğin {$limit} grubun yaklaşık %70'i şu kaynaklardan olsun: Mezopotamya Ajansı, Bianet, Rudaw, Channel8 (Kürt bölgesi/siyaseti odaklı kaynaklar). Bu oranı tutturacak kadar aday yoksa (ör. o kaynaklardan o saat az haber gelmişse) zorlama, mevcut en iyi adaylardan seç — asıl öncelik yukarıdaki 1-2-3 sıralaması.\n\n"
		. $list . "\n"
		. "Sadece seçtiğin {$limit} grubu, her grubun aday numaralarını içeren bir dizi dizisi olarak JSON döndür, başka hiçbir şey yazma: {\"groups\": [[3, 7], [1], [5, 2, 9]]}";

	// Gruplama/önem sıralama basit bir sınıflandırma işi ve her saat birkaç kez, uzun aday
	// listesiyle çağrılıyor (girdi token'ının çoğu burada) — Haiku ile ~2-3 kat ucuz.
	$res = veng_oh_call_claude( array(
		'model'      => 'claude-haiku-4-5',
		'max_tokens' => 512,
		'messages'   => array( array( 'role' => 'user', 'content' => $prompt ) ),
	), 30, 'gruplama' );

	if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
		veng_oh_log( 'Gruplama/önem sıralama isteği başarısız, ilk ' . $limit . ' aday tek tek kullanılıyor.' );
		return $fallback;
	}

	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	$text = '';
	foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
		if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
			$text = $block['text'];
			break;
		}
	}
	if ( ! preg_match( '/\{[\s\S]*\}/', $text, $m ) ) {
		return $fallback;
	}
	$parsed = json_decode( $m[0], true );
	if ( $allow_empty && isset( $parsed['groups'] ) && is_array( $parsed['groups'] ) && ! $parsed['groups'] ) {
		return array(); // model: bu turda yayına değer haber yok
	}
	if ( empty( $parsed['groups'] ) || ! is_array( $parsed['groups'] ) ) {
		return $fallback;
	}

	$stories = array();
	foreach ( $parsed['groups'] as $group ) {
		if ( ! is_array( $group ) ) {
			continue;
		}
		$story = array();
		foreach ( $group as $n ) {
			$idx = (int) $n - 1;
			if ( isset( $candidates[ $idx ] ) ) {
				$story[] = $candidates[ $idx ];
			}
		}
		if ( $story ) {
			$stories[] = veng_oh_keep_coherent_members( $story );
		}
		if ( count( $stories ) >= $limit ) {
			break;
		}
	}

	return $stories ? $stories : $fallback;
}

/** Karşılaştırma için anlamlı kelime kökleri (ilk 5 harf: Türkçe ekleri yutar), yaygın sözcükler hariç. */
function veng_oh_topic_stems( $item ) {
	static $stop = array( 'açıkl', 'söyle', 'belir', 'ilişk', 'kapsa', 'ardın', 'sonra', 'türki', 'olara', 'yapıl', 'yaptı', 'önemli', 'bilgi', 'başka', 'hakkı', 'ilgil', 'birlik', 'başka', 'cumhu', 'ifade', 'dikka', 'görev', 'değer', 'yönel', 'ortay', 'güncel', 'haber', 'sürec', 'süreç', 'konuş', 'konus', 'oldu', 'daha', 'kamuo', 'demok', 'toplu', 'barış', 'hükü', 'siyas', 'parti', 'devle', 'milli', 'meclis' );
	$text  = mb_strtolower( $item['title'] . ' ' . ( $item['summary'] ?? '' ), 'UTF-8' );
	$stems = array();
	foreach ( preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
		if ( mb_strlen( $w ) < 5 ) {
			continue;
		}
		$s = mb_substr( $w, 0, 5 );
		if ( ! in_array( $s, $stop, true ) ) {
			$stems[ $s ] = true;
		}
	}
	return $stems;
}

/**
 * Gruplama yapay zekâsı "aynı olay" demesine rağmen alakasız haberleri birleştirebiliyor
 * (ör. Şemdinli yıl dönümü + MİT Başkanı açıklaması + bir sanatçının başsağlığı haberi tek
 * habere dönüşmüş, görsel de üçüncüsünden gelmişti). Çapa = grubun ilk üyesi; çapayla en az
 * 2 ortak anlamlı kelime kökü paylaşmayan üyeler gruptan çıkarılır. Çıkarılanlar yayınlanmadığı
 * için sonraki taramada kendi başlarına aday olarak yine değerlendirilir.
 */
function veng_oh_keep_coherent_members( $story ) {
	if ( count( $story ) <= 1 ) {
		return $story;
	}
	$anchor = veng_oh_topic_stems( $story[0]['item'] );
	$kept   = array( $story[0] );
	foreach ( array_slice( $story, 1, 2 ) as $c ) {
		if ( count( array_intersect_key( $anchor, veng_oh_topic_stems( $c['item'] ) ) ) >= 2 ) {
			$kept[] = $c;
		} else {
			veng_oh_log( 'Gruplama alakasız haberi gruptan çıkardı: "' . mb_substr( $c['item']['title'], 0, 70 ) . '" ≠ "' . mb_substr( $story[0]['item']['title'], 0, 70 ) . '"' );
		}
	}
	return $kept;
}

/**
 * Verilen yazı ID'lerini (ve öne çıkan görsellerini) toplu SQL ile siler — wp_delete_post()
 * döngüsü binlerce kayıtta çok yavaş kalıp 500/502 hatasına yol açıyordu, bu çok daha hızlı.
 */
function veng_oh_bulk_delete_posts( $post_ids ) {
	global $wpdb;
	if ( empty( $post_ids ) ) {
		return array( 'posts' => 0, 'attachments' => 0, 'files' => 0 );
	}

	// Görselleri (öne çıkan resim) silinmeden önce dosya yollarını topla.
	$attachment_ids = array();
	foreach ( $post_ids as $pid ) {
		$thumb_id = get_post_thumbnail_id( $pid );
		if ( $thumb_id ) {
			$attachment_ids[] = (int) $thumb_id;
		}
	}
	$attachment_ids = array_unique( $attachment_ids );

	$files_deleted = 0;
	foreach ( $attachment_ids as $aid ) {
		$file = get_attached_file( $aid );
		if ( $file && file_exists( $file ) ) {
			$dir = dirname( $file );
			$meta = wp_get_attachment_metadata( $aid );
			if ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $s ) {
					$sf = $dir . '/' . $s['file'];
					if ( file_exists( $sf ) ) {
						@unlink( $sf );
					}
				}
			}
			@unlink( $file );
			$files_deleted++;
		}
	}

	$post_chunks = array_chunk( $post_ids, 200 );
	foreach ( $post_chunks as $chunk ) {
		$list = implode( ',', array_map( 'intval', $chunk ) );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" );
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$list})" );
		$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID IN ({$list})" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})" );
	}

	if ( ! empty( $attachment_ids ) ) {
		$att_chunks = array_chunk( $attachment_ids, 200 );
		foreach ( $att_chunks as $chunk ) {
			$list = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" );
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})" );
		}
	}

	return array( 'posts' => count( $post_ids ), 'attachments' => count( $attachment_ids ), 'files' => $files_deleted );
}

/**
 * Sputnik Türkiye artık kaynak listesinde değil (görsellerinde gömülü logo/yazı vardı) —
 * ama daha önce çekilmiş Sputnik kaynaklı yazılar sitede duruyor. Bu fonksiyon SADECE
 * SAYAR, hiçbir şeyi silmez — silme ayrı, kullanıcının elle bastığı bir butonla, burada
 * gösterilen sayıyı gördükten sonra yapılır (geçmişteki yanlış toplu silme sonrası
 * verilen söz: önce kesin sayı göster, sonra onayla).
 */
function veng_oh_count_sputnik_posts() {
	global $wpdb;
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_veng_source_name'
		 WHERE p.post_type IN ('post','makale') AND p.post_status IN ('publish','draft','pending','future')
		 AND m.meta_value LIKE %s",
		'%Sputnik%'
	) );
	return array( 'ids' => $ids, 'count' => count( $ids ) );
}

/**
 * Sputnik kaynaklı yazıları ÇÖPE taşır (kalıcı silmez) — wp_trash_post() kullanır,
 * raw SQL değil, bu yüzden kategori sayıları (term_taxonomy.count) bozulmaz ve
 * istenirse Çöp Kutusu'ndan geri alınabilir.
 */
function veng_oh_delete_sputnik_posts( $ids ) {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}
	$deleted = 0;
	foreach ( $ids as $id ) {
		if ( wp_trash_post( $id ) ) {
			$deleted++;
		}
	}
	return $deleted;
}

/**
 * Sahipsiz medya: hiçbir yazının öne çıkan görseli olmayan VE var olan bir yazıya
 * bağlı olmayan (post_parent'ı 0 ya da artık var olmayan bir yazıya işaret eden)
 * görseller. Logo/site ikonu gibi aktif kullanılan görseller açıkça hariç tutulur.
 * ÖNEMLİ: Geçen seferki tarih-bazlı silme beklenenden çok fazlasını sildiği için,
 * bu fonksiyon SADECE SAYAR — hiçbir şeyi otomatik silmez. Silme ayrı, kullanıcının
 * elle bastığı bir butonla, burada gösterilen sayıyı gördükten sonra yapılır.
 */
function veng_oh_count_orphaned_media() {
	global $wpdb;
	$protected = array_filter( array(
		(int) get_theme_mod( 'custom_logo' ),
		(int) get_option( 'site_icon' ),
	) );

	// meta_value indekssiz: her görsel için "öne çıkan görsel mi" alt sorgusu postmeta'yı
	// görsel sayısı kadar tarıyordu. Öne çıkan görsel ID'leri tek sorguyla PHP'ye alınır.
	$thumb_ids = array_flip( array_map( 'intval', $wpdb->get_col(
		"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id'"
	) ) );

	// Dosya yolu da aynı sorguda gelir — get_attached_file() görsel başına ayrı sorgu atıyordu.
	$rows = $wpdb->get_results(
		"SELECT a.ID, fm.meta_value AS file FROM {$wpdb->posts} a
		 LEFT JOIN {$wpdb->posts} parent ON parent.ID = a.post_parent
		 LEFT JOIN {$wpdb->postmeta} fm ON fm.post_id = a.ID AND fm.meta_key = '_wp_attached_file'
		 WHERE a.post_type = 'attachment' AND ( a.post_parent = 0 OR parent.ID IS NULL )"
	);

	$basedir = trailingslashit( wp_get_upload_dir()['basedir'] );
	$ids = array();
	$total_bytes = 0;
	foreach ( $rows as $row ) {
		$aid = (int) $row->ID;
		if ( isset( $thumb_ids[ $aid ] ) || in_array( $aid, $protected, true ) ) {
			continue;
		}
		$ids[] = $aid;
		if ( $row->file ) {
			$file = path_is_absolute( $row->file ) ? $row->file : $basedir . $row->file;
			if ( file_exists( $file ) ) {
				$total_bytes += filesize( $file );
			}
		}
	}

	return array( 'ids' => $ids, 'count' => count( $ids ), 'bytes' => $total_bytes );
}

/** Yukarıdaki fonksiyonun bulduğu sahipsiz medyayı kalıcı olarak siler (dosya + kayıt). */
function veng_oh_delete_orphaned_media( $ids ) {
	global $wpdb;
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}
	$files_deleted = 0;
	foreach ( $ids as $aid ) {
		$file = get_attached_file( $aid );
		if ( $file && file_exists( $file ) ) {
			$dir = dirname( $file );
			$meta = wp_get_attachment_metadata( $aid );
			if ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $s ) {
					$sf = $dir . '/' . $s['file'];
					if ( file_exists( $sf ) ) {
						@unlink( $sf );
					}
				}
			}
			@unlink( $file );
			$files_deleted++;
		}
	}
	if ( ! empty( $ids ) ) {
		$chunks = array_chunk( $ids, 200 );
		foreach ( $chunks as $chunk ) {
			$list = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" );
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})" );
		}
	}
	return array( 'deleted' => count( $ids ), 'files' => $files_deleted );
}

/**
 * Eski tek seferlik işler (tam temizlik + acil kategori doldurma) her admin isteğinde
 * plugins_loaded'da SENKRON çalışıyordu: doldurma 24 RSS kaynağını çekip Claude'a 6 haber
 * yazdırıyor, kilitsiz — plugins.php, Oto Haber sayfası, heartbeat hepsi bunu tetikleyip
 * admin'i kilitliyordu. Temizlik ise bayrak kaybolursa TÜM otomatik haberleri silerdi.
 * İkisi de kaldırıldı; bayraklar kalıcı olarak "tamamlandı" işaretlenir.
 */
function veng_oh_force_disable_legacy_jobs() {
	foreach ( array( 'veng_oh_full_wipe_v1_done', 'veng_oh_emergency_fill_2026_10_done', 'veng_oh_fresh_restart_2026_09_done', 'veng_oh_emergency_fill_v2_restarted' ) as $flag ) {
		if ( '1' !== get_option( $flag ) ) {
			update_option( $flag, '1' );
		}
	}
}
add_action( 'plugins_loaded', 'veng_oh_force_disable_legacy_jobs', 1 );

/**
 * KALDIRILDI (v1.0.13): "son 1 günden eski her şeyi sil" görevi öngörülenden çok daha
 * fazla yazıyı (yüzlerce/binlerce, sadece hedeflenen ~500 değil) kalıcı olarak sildi —
 * bu fonksiyon artık hiçbir yerden çağrılmıyor. Bu satırlar bilinçli olarak burada
 * bırakıldı: bir daha ASLA tarih bazlı, sınırsız/geniş kapsamlı bir otomatik silme
 * görevi eklenmemesi gerektiğinin hatırlatıcısı olarak.
 * Aşağıdaki fonksiyon, zaten bu sürümü yüklemiş sitelerde görevin bir daha hiç
 * çalışmayacağından emin olmak için bayrağı zorla "tamamlandı" işaretler.
 */
function veng_oh_force_disable_date_cleanup() {
	if ( '1' !== get_option( 'veng_oh_date_cleanup_2026_10_done' ) ) {
		update_option( 'veng_oh_date_cleanup_2026_10_done', '1' );
	}
}
add_action( 'plugins_loaded', 'veng_oh_force_disable_date_cleanup', 1 );


function veng_oh_activate() {
	if ( ! wp_next_scheduled( 'veng_oh_import_event' ) ) {
		// Zamanı "şimdi" vermek ilk taramayı hemen "vadesi geldi" yapar — senkron çalıştırmaya
		// gerek yok, dışarıdan kurulan cron ping (cron-job.org/UptimeRobot) birkaç dakika
		// içinde wp-cron.php'yi tetikleyip bunu otomatik çalıştırır. Aktivasyon isteğinin
		// kendi içinde ağır işi senkron yapmak, zayıf sunucularda 502/zaman aşımına yol açıyordu.
		wp_schedule_event( time(), 'hourly', 'veng_oh_import_event' );
	}
}
register_activation_hook( __FILE__, 'veng_oh_activate' );

/**
 * Zaten aktif kurulumlarda eski 15 dakikalık zamanlama hâlâ kayıtlı duruyor —
 * eklenti güncellemesi activation hook'unu tekrar tetiklemiyor, bu yüzden bir
 * kerelik burada eskisini iptal edip 'hourly' ile yeniden kuruyoruz.
 */
function veng_oh_migrate_to_hourly_schedule() {
	if ( '1' === get_option( 'veng_oh_hourly_migration_done' ) ) {
		return;
	}
	wp_clear_scheduled_hook( 'veng_oh_import_event' );
	wp_schedule_event( time(), 'hourly', 'veng_oh_import_event' );
	update_option( 'veng_oh_hourly_migration_done', '1' );
}
add_action( 'plugins_loaded', 'veng_oh_migrate_to_hourly_schedule', 5 );

function veng_oh_deactivate() {
	$timestamp = wp_next_scheduled( 'veng_oh_import_event' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'veng_oh_import_event' );
	}
}
register_deactivation_hook( __FILE__, 'veng_oh_deactivate' );

/** Ayarlar sayfası: tek yerde API anahtarı, yayın modu, durum ve manuel çalıştırma. */
function veng_oh_register_settings_page() {
	add_menu_page( 'Oto Haber AI', 'Oto Haber AI', 'manage_options', 'veng-oto-haber', 'veng_oh_settings_page', 'dashicons-rss', 25 );
}
add_action( 'admin_menu', 'veng_oh_register_settings_page' );

/**
 * Ayarlar sayfasındaki ağır istatistikler (otomatik haber sayısı, yazar dağılımı, sahipsiz
 * görsel, Sputnik) sayfa isteğinde HİÇ hesaplanmaz. "Önbellek boşsa sayfada hesapla" deseni
 * işe yaramıyordu: ilk hesap zaman aşımına düşünce önbellek hiç dolmuyor, her tıklama aynı
 * ağır sorguyu baştan başlatıp admin'i kilitliyordu. Artık wp-cron'da hesaplanıp transient'e
 * yazılıyor; sayfa sadece okuyor, yoksa "hesaplanıyor" gösterip arka plan işini tetikliyor.
 */
function veng_oh_stats_cache_get( $key ) {
	$value = get_transient( $key );
	if ( false === $value ) {
		veng_oh_schedule_stats_refresh();
	}
	return $value;
}

function veng_oh_schedule_stats_refresh() {
	if ( get_transient( 'veng_oh_stats_refreshing' ) ) {
		return;
	}
	set_transient( 'veng_oh_stats_refreshing', 1, 10 * MINUTE_IN_SECONDS );
	wp_schedule_single_event( time(), 'veng_oh_refresh_stats_event' );
	if ( function_exists( 'spawn_cron' ) ) {
		spawn_cron();
	}
}

function veng_oh_refresh_stats() {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}
	set_transient( 'veng_oh_admin_stats', veng_oh_compute_admin_stats(), HOUR_IN_SECONDS );
	$sputnik = veng_oh_count_sputnik_posts();
	set_transient( 'veng_oh_sputnik_count', array( 'count' => $sputnik['count'] ), HOUR_IN_SECONDS );
	delete_transient( 'veng_oh_stats_refreshing' );
}
add_action( 'veng_oh_refresh_stats_event', 'veng_oh_refresh_stats' );

function veng_oh_compute_admin_stats() {
	global $wpdb;
	$auto_post_count = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
		 WHERE p.post_type IN ('post','makale') AND p.post_status = 'publish'",
		'_veng_source_name'
	) );
	// "_veng_source_name" etiketi olmayan yazılar: ya elle yazılmış, ya da bu eklentiden
	// ÖNCEKİ bir sistemin eklediği eski kayıtlar olabilir. Hangisi olduğunu güvenle ayırt
	// etmeden toplu silmek riskli — bu yüzden sadece yazara göre sayıp GÖSTERİYORUZ,
	// otomatik silmiyoruz. Hangi yazarın "bot/eski sistem" olduğu bu listeden anlaşılır.
	$unmarked_by_author = $wpdb->get_results(
		"SELECT p.post_author, COUNT(*) cnt, MIN(p.post_date) oldest, MAX(p.post_date) newest
		 FROM {$wpdb->posts} p
		 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_veng_source_name'
		 WHERE p.post_type IN ('post','makale') AND p.post_status = 'publish' AND m.post_id IS NULL
		 GROUP BY p.post_author ORDER BY cnt DESC"
	);

	return array(
		'auto_post_count'    => $auto_post_count,
		'unmarked_by_author' => $unmarked_by_author,
		'repair_count'       => veng_oh_repair_count(),
	);
}

function veng_oh_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_POST['veng_oh_save_settings'] ) && check_admin_referer( 'veng_oh_settings' ) ) {
		update_option( 'veng_oh_anthropic_api_key', sanitize_text_field( wp_unslash( $_POST['veng_oh_anthropic_api_key'] ?? '' ) ) );
		update_option( 'veng_oh_monthly_budget', max( 1, (float) ( $_POST['veng_oh_monthly_budget'] ?? 60 ) ) );
		update_option( 'veng_oh_rewrite_model', 'sonnet' === ( $_POST['veng_oh_rewrite_model'] ?? 'haiku' ) ? 'sonnet' : 'haiku' );
		echo '<div class="notice notice-success"><p>Ayarlar kaydedildi.</p></div>';
	}

	if ( isset( $_POST['veng_oh_run_now'] ) && check_admin_referer( 'veng_oh_settings' ) ) {
		// ÖNEMLİ: veng_oh_run_import() önceden burada DOĞRUDAN çağrılıyordu — yani
		// bu admin sayfasının kendi HTTP isteği, tüm RSS kaynakları (kaynak başına
		// 15sn'ye kadar) + Claude çağrıları (her biri 40sn'ye kadar) bitene kadar
		// bloke oluyordu. Tek tıkla bile bu toplam süre Cloudflare'ın origin zaman
		// aşımını (~100sn) kolayca geçip 520 üretiyordu. Artık wp-cron'un kendi
		// kullandığı aynı arka plan tetikleme deseniyle (spawn_cron) işi hemen
		// kuyruğa alıp bu sayfanın isteğini ANINDA bitiriyoruz — tarama arka planda,
		// ayrı bir istekte çalışır, kilit (veng_oh_import_running) üst üste binmeyi
		// zaten engelliyor.
		wp_schedule_single_event( time(), 'veng_oh_import_event' );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		echo '<div class="notice notice-success"><p>Tarama arka planda başlatıldı. 30-60 saniye sonra bu sayfayı yenile, "Son Çalışma" kısmında sonucu görürsün.</p></div>';
	}

	if ( isset( $_POST['veng_oh_repair_start'] ) && check_admin_referer( 'veng_oh_settings' ) ) {
		// Eski denemeleri sıfırla ki bu butona basınca hepsi yeniden denensin.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_veng_repair_tries'" );
		delete_option( 'veng_oh_repair_stats' );
		delete_transient( 'veng_oh_repair_running' );
		update_option( 'veng_oh_repair_active', 1, true ); // zincir koparsa watchdog yeniden başlatır
		wp_clear_scheduled_hook( 'veng_oh_repair_event' );
		wp_schedule_single_event( time(), 'veng_oh_repair_event' );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		echo '<div class="notice notice-success"><p>Taslak haberlerin yeniden yazımı arka planda başladı (her turda 2 haber, kendiliğinden devam eder; geçici API hatasında 5 dk bekler). Sayfayı birkaç dakika sonra yenile.</p></div>';
	}

	if ( isset( $_POST['veng_oh_reset_daily_count'] ) && check_admin_referer( 'veng_oh_settings' ) ) {
		delete_option( 'veng_oh_daily_count' );
		echo '<div class="notice notice-success"><p>Günlük sayaç (toplam + bölge dağılımı) sıfırlandı. Bu sadece sayacı sıfırlar, yazı silmez.</p></div>';
	}

	if ( isset( $_POST['veng_oh_delete_sputnik_posts'] ) && check_admin_referer( 'veng_oh_settings' ) ) {
		$sputnik = veng_oh_count_sputnik_posts();
		$batch = array_slice( $sputnik['ids'], 0, 200 );
		$deleted = veng_oh_delete_sputnik_posts( $batch );
		$remaining = $sputnik['count'] - $deleted;
		delete_transient( 'veng_oh_sputnik_count' );
		echo '<div class="notice notice-success"><p>' . intval( $deleted ) . ' Sputnik kaynaklı haber çöpe taşındı (geri alınabilir).' . ( $remaining > 0 ? ' Hâlâ ' . intval( $remaining ) . ' tane kaldı, butona tekrar bas.' : ' Hepsi temizlendi.' ) . '</p></div>';
	}

	$api_key = get_option( 'veng_oh_anthropic_api_key', '' );
	$last = get_option( 'veng_oh_last_run' );
	$next_cron = wp_next_scheduled( 'veng_oh_import_event' );
	$daily_count = veng_oh_get_daily_count();
	$admin_stats = veng_oh_stats_cache_get( 'veng_oh_admin_stats' );
	$auto_post_count = $admin_stats ? $admin_stats['auto_post_count'] : null;
	$unmarked_by_author = $admin_stats ? $admin_stats['unmarked_by_author'] : array();
	$repair_count       = ( $admin_stats && isset( $admin_stats['repair_count'] ) ) ? (int) $admin_stats['repair_count'] : null;
	$repair_stats       = get_option( 'veng_oh_repair_stats', array() );
	$dc            = $daily_count;
	$source_counts = $dc['sources'] ?? array();
	$cand_by_src   = array();
	$sel_lines     = array();
	if ( $last ) {
		foreach ( (array) $last['lines'] as $line ) {
			if ( 0 === strpos( $line, 'Seçildi' ) ) {
				$sel_lines[] = $line;
			} elseif ( preg_match( '/^(.*)\/[^\/]+: (?:(\d+) aday|alınamadı)$/u', $line, $mm ) ) {
				$cand_by_src[ $mm[1] ] = ( $cand_by_src[ $mm[1] ] ?? 0 ) + ( isset( $mm[2] ) ? (int) $mm[2] : 0 );
				if ( ! isset( $mm[2] ) ) {
					$cand_by_src[ $mm[1] . '|err' ] = true;
				}
			}
		}
	}
	$known_sources = array_values( array_unique( array_map( function ( $f ) { return $f['source']; }, veng_oh_feeds() ) ) );
	usort( $known_sources, function ( $a, $b ) use ( $source_counts ) {
		return ( $source_counts[ $b ] ?? 0 ) <=> ( $source_counts[ $a ] ?? 0 );
	} );
	$last_api_error = get_option( 'veng_oh_last_api_error' );
	$has_api_error  = $last_api_error && ! empty( $last_api_error['reason'] );
	$pct = function ( $v, $max ) {
		return $max > 0 ? max( 0, min( 100, (int) round( $v / $max * 100 ) ) ) : 0;
	};
	$month   = veng_oh_month_spend();
	$budget  = veng_oh_monthly_budget();
	$mpct    = $pct( $month['cost'], $budget );
	$mclass  = $mpct >= 100 ? 'bad' : ( $mpct >= 80 ? 'warn' : '' );
	$regions = array(
		array( 'Kürt bölgesi', (int) $dc['kurdish'], VENG_OH_KURDISH_DAILY_MIN, 'hedef' ),
		array( 'Dünya', (int) $dc['world'], VENG_OH_WORLD_DAILY_CAP, 'tavan' ),
		array( 'Diğer', (int) $dc['other'], VENG_OH_DAILY_CAP, '' ),
		array( 'Bölge spor', (int) ( $dc['bolge_spor'] ?? 0 ), VENG_OH_REGIONAL_SPORTS_DAILY_CAP, 'ek hak' ),
	);
	$sel_show    = array_slice( $sel_lines, 0, 4 );
	$feed_errors = get_option( 'veng_oh_feed_errors', array() );
	$feed_errors = is_array( $feed_errors ) ? $feed_errors : array();
	$rcol        = array( array( '#ef4444', '#22c55e', '#facc15' ), array( '#38bdf8', '#6366f1', '' ), array( '#94a3b8', '#8b5cf6', '' ), array( '#fb923c', '#ec4899', '' ) );
	?>
	<div class="wrap vo">
		<hr class="wp-header-end" style="display:none">
		<style>
			html.wp-toolbar,body{overflow:hidden}
			#wpfooter{display:none}
			#wpbody-content{padding-bottom:0}
			.vo{--ink:#0f172a;--mut:#64748b;--line:#e8ebf4;--card:#fff;--acc:#7c5cff;--acc2:#22d3ee;--ok:#10b981;--warn:#f59e0b;--bad:#ef4444;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);font-size:12.5px;margin:12px 18px 0 6px;height:calc(100vh - 32px - 24px);display:flex;flex-direction:column;gap:14px;overflow:hidden}
			.vo *{box-sizing:border-box}
			@keyframes vo-up{from{opacity:0;transform:translateY(16px) scale(.985)}to{opacity:1;transform:none}}
			@keyframes vo-grow{from{width:0}to{width:var(--w)}}
			@keyframes vo-shine{to{transform:translateX(100%)}}
			@keyframes vo-ping{0%{box-shadow:0 0 0 0 rgba(16,185,129,.55)}80%,100%{box-shadow:0 0 0 9px rgba(16,185,129,0)}}
			@keyframes vo-aurora{0%{background-position:0% 40%}100%{background-position:100% 60%}}
			@keyframes vo-float{0%,100%{transform:translate(0,0) scale(1)}50%{transform:translate(30px,-18px) scale(1.12)}}
			@keyframes vo-pop{from{opacity:0;transform:scale(.8)}to{opacity:1;transform:none}}
			@keyframes vo-slide{from{opacity:0;transform:translateX(18px)}to{opacity:1;transform:none}}
			@keyframes vo-dash{from{stroke-dasharray:0 264}}
			@keyframes vo-toast{0%{opacity:0;transform:translateY(-12px)}6%{opacity:1;transform:none}88%{opacity:1}100%{opacity:0;visibility:hidden;pointer-events:none}}
			.vo .notice{position:fixed;top:46px;right:24px;z-index:100000;width:min(420px,90vw);margin:0;padding:12px 16px;border-radius:14px;border:0;border-left:4px solid var(--acc);box-shadow:0 20px 40px -16px rgba(15,23,42,.45);animation:vo-toast 7s ease forwards}
			#wpbody-content>.notice{position:fixed;top:46px;right:24px;z-index:100000;width:min(420px,90vw);margin:0;border-radius:14px;box-shadow:0 20px 40px -16px rgba(15,23,42,.45);animation:vo-toast 7s ease forwards}

			.vo-hero{flex:none;position:relative;overflow:hidden;border-radius:22px;padding:18px 26px 18px;color:#fff;background:radial-gradient(520px 260px at 88% -25%,rgba(236,72,153,.55),transparent 62%),radial-gradient(560px 280px at 62% 130%,rgba(250,204,21,.22),transparent 60%),radial-gradient(620px 260px at -2% 115%,rgba(34,211,238,.38),transparent 60%),radial-gradient(500px 240px at 40% -30%,rgba(124,92,255,.6),transparent 60%),linear-gradient(120deg,#070a1c,#1a1459,#3b1a7a,#0b2a63);background-size:100% 100%,100% 100%,100% 100%,100% 100%,260% 260%;animation:vo-aurora 14s ease-in-out infinite alternate;box-shadow:0 24px 56px -26px rgba(32,24,120,.65)}
			.vo-hero:after{content:"";position:absolute;inset:0;background-image:linear-gradient(rgba(255,255,255,.04) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.04) 1px,transparent 1px);background-size:32px 32px;-webkit-mask-image:linear-gradient(180deg,#000,transparent 90%);mask-image:linear-gradient(180deg,#000,transparent 90%);pointer-events:none}
			.vo-hero>*{position:relative;z-index:1}
			.vo-orb{position:absolute!important;border-radius:50%;filter:blur(40px);opacity:.5;pointer-events:none;animation:vo-float 11s ease-in-out infinite}
			.vo-orb.a{width:220px;height:220px;right:12%;top:-90px;background:#7c5cff}
			.vo-orb.b{width:180px;height:180px;left:30%;bottom:-100px;background:#22d3ee;animation-delay:-5s}.vo-orb.c{width:150px;height:150px;left:58%;top:-70px;background:#ec4899;animation-delay:-8s;opacity:.38}
			.vo-top{display:flex;justify-content:space-between;gap:18px;align-items:center}
			.vo-kicker{display:inline-flex;gap:10px;align-items:center;font-size:10px;letter-spacing:.26em;font-weight:700;color:#b9c3ff;text-transform:uppercase}
			.vo-kicker i{width:22px;height:2px;background:linear-gradient(90deg,var(--acc2),var(--acc));border-radius:2px}
			.vo h1.vo-title{font-size:28px;line-height:1.1;margin:7px 0 5px;padding:0;color:#fff;font-weight:800;letter-spacing:-.025em;background:linear-gradient(90deg,#fff 40%,#b9c3ff);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
			.vo-sub{margin:0;max-width:560px;color:#c7cdf0;font-size:12px;line-height:1.55}
			.vo-right{display:flex;align-items:center;gap:16px}
			.vo-pills{display:flex;gap:7px;flex-wrap:wrap;justify-content:flex-end;max-width:330px}
			.vo-pill{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:999px;font-size:11.5px;font-weight:600;background:rgba(255,255,255,.09);border:1px solid rgba(255,255,255,.17);-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);color:#e8ebff;cursor:default;font-family:inherit}
			button.vo-pill{cursor:pointer}button.vo-pill:hover{background:rgba(255,255,255,.17)}
			.vo-pill b{font-weight:700;color:#fff}
			.vo-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#94a3b8;flex:none}
			.vo-dot.ok{background:var(--ok);animation:vo-ping 2s infinite}.vo-dot.mid{background:#f59e0b;box-shadow:0 0 0 3px rgba(245,158,11,.25)}
			.vo-dot.bad{background:var(--bad);box-shadow:0 0 0 3px rgba(239,68,68,.3)}
			.vo-ring{position:relative;width:78px;height:78px;flex:none}
			.vo-ring svg{width:100%;height:100%;transform:rotate(-90deg)}
			.vo-ring circle{fill:none;stroke-width:7;stroke-linecap:round}
			.vo-ring .bg{stroke:rgba(255,255,255,.14)}
			.vo-ring .fg{stroke:url(#vo-g);transition:stroke-dasharray 1s linear}
			.vo-ring .mid{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1.15}
			.vo-ring .mid b{font-size:14px;font-weight:800;font-variant-numeric:tabular-nums}
			.vo-ring .mid small{font-size:8.5px;letter-spacing:.14em;text-transform:uppercase;color:#aab4ee;font-weight:700}
			.vo-kpis{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-top:14px}
			.vo-kpi{position:relative;overflow:hidden;padding:11px 14px;border-radius:15px;background:linear-gradient(160deg,rgba(255,255,255,.11),rgba(255,255,255,.04));border:1px solid rgba(255,255,255,.16);border-top:2px solid var(--k1,#22d3ee);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);animation:vo-up .7s cubic-bezier(.2,.8,.2,1) both;animation-delay:calc(var(--i,0)*90ms + 150ms);transition:transform .25s,background .25s}
			.vo-kpi:hover{transform:translateY(-3px);background:linear-gradient(160deg,rgba(255,255,255,.17),rgba(255,255,255,.06))}.vo-kpi:before{content:"";position:absolute;right:-30px;top:-30px;width:110px;height:110px;border-radius:50%;background:radial-gradient(circle,var(--k1,#22d3ee),transparent 68%);opacity:.32;pointer-events:none}.vo-kpi>*{position:relative}
			.vo-kpi small{display:block;font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--k1,#aab4ee);font-weight:800;filter:brightness(1.35)}
			.vo-kpi strong{display:block;margin:4px 0 8px;font-size:24px;line-height:1;font-weight:800;letter-spacing:-.025em;font-variant-numeric:tabular-nums}
			.vo-kpi strong span{font-size:12px;color:#aab4ee;font-weight:600;margin-left:4px;letter-spacing:0}
			.vo-kpi .vo-sm{display:block;font-size:10.5px;color:#aab4ee;margin-top:-3px}
			.vo-bar{position:relative;height:6px;border-radius:99px;background:rgba(255,255,255,.15);overflow:hidden}
			.vo-bar>i{position:relative;display:block;width:var(--w);height:100%;border-radius:99px;background:linear-gradient(90deg,var(--k1,#22d3ee),var(--km,var(--k2,#7c5cff)),var(--k2,#7c5cff));overflow:hidden;animation:vo-grow 1.2s .35s cubic-bezier(.2,.8,.2,1) both}
			.vo-bar>i:after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,transparent,rgba(255,255,255,.6),transparent);transform:translateX(-100%);animation:vo-shine 2.6s 1.6s infinite}
			.vo-bar.warn>i{background:linear-gradient(90deg,#fbbf24,#f97316)}
			.vo-bar.bad>i{background:linear-gradient(90deg,#fb7185,#ef4444)}

			.vo-main{flex:1;min-height:0;display:grid;grid-template-columns:1.05fr 1fr 1fr;gap:14px}
			.vo-col{display:grid;gap:14px;min-width:0;min-height:0;grid-template-rows:auto minmax(0,1fr)}
			.vo-card{position:relative;min-height:0;overflow:hidden;background:var(--card);border:1px solid var(--line);border-radius:20px;padding:16px 20px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 18px 40px -28px rgba(30,41,120,.35);animation:vo-up .75s cubic-bezier(.2,.8,.2,1) both;animation-delay:calc(var(--i,0)*110ms + 250ms);transition:box-shadow .3s,transform .3s}
			.vo-card:before{content:"";position:absolute;inset:0;border-radius:inherit;background:radial-gradient(260px circle at var(--mx,50%) var(--my,0%),rgba(124,92,255,.11),transparent 70%);opacity:0;transition:opacity .3s;pointer-events:none}
			.vo-card:hover:before{opacity:1}
			.vo-card:hover{box-shadow:0 1px 2px rgba(15,23,42,.05),0 26px 50px -26px rgba(60,41,200,.45)}
			.vo-card>*{position:relative}
			.vo-card h2{display:flex;align-items:center;gap:9px;margin:0 0 3px;padding:0;font-size:14px;font-weight:750;letter-spacing:-.01em;color:var(--ink)}
			.vo-card h2 em{font-style:normal;font-size:9.5px;font-weight:800;color:var(--c1,#5b3df5);background:color-mix(in srgb,var(--c1,#7c5cff) 12%,#fff);padding:2px 9px;border-radius:99px;letter-spacing:.06em}.vo-card:after{content:"";position:absolute;left:22px;right:22px;top:0;height:3px;border-radius:0 0 8px 8px;background:linear-gradient(90deg,var(--c1,#7c5cff),var(--c2,#22d3ee));opacity:.9}.vo-ico{display:inline-grid;place-items:center;flex:none;width:28px;height:28px;border-radius:9px;background:linear-gradient(135deg,var(--c1,#7c5cff),var(--c2,#22d3ee));box-shadow:0 8px 16px -8px var(--c1,#7c5cff)}.vo-ico svg{width:15px;height:15px;stroke:#fff;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
			.vo-desc{margin:0 0 11px;font-size:11.5px;color:var(--mut);line-height:1.5}
			.vo-field{margin-bottom:11px}
			.vo-field label{display:block;font-size:10.5px;font-weight:700;color:#334155;margin-bottom:5px;letter-spacing:.05em;text-transform:uppercase}
			.vo-field input{width:100%;height:38px;border-radius:11px;border:1.5px solid var(--line);background:#f8f9fd;padding:0 13px;font-size:13px;color:var(--ink);box-shadow:none;transition:all .18s}
			.vo-field input:focus{outline:0;border-color:var(--acc);background:#fff;box-shadow:0 0 0 4px rgba(124,92,255,.16)}
			.vo-hint{margin:5px 0 0;font-size:11.5px;color:var(--mut);line-height:1.5}
			.vo-ok{color:#047857;font-weight:700}.vo-no{color:#be123c;font-weight:700}
			.vo-row{display:grid;grid-template-columns:120px 1fr;gap:14px;align-items:start}
			.vo-btns{display:flex;flex-wrap:wrap;gap:8px}
			.vo-btn{appearance:none;border:0;cursor:pointer;height:38px;padding:0 16px;border-radius:11px;font-size:12px;font-weight:700;letter-spacing:.01em;transition:all .18s;font-family:inherit;position:relative;overflow:hidden}
			.vo-btn.pri{color:#fff;background:linear-gradient(135deg,#8b5cf6,#d946ef 60%,#ec4899);box-shadow:0 10px 22px -10px rgba(217,70,239,.9)}
			.vo-btn.pri:after{content:"";position:absolute;inset:0;background:linear-gradient(100deg,transparent 30%,rgba(255,255,255,.35),transparent 70%);transform:translateX(-120%);transition:transform .6s}
			.vo-btn.pri:hover:after{transform:translateX(120%)}
			.vo-btn.pri:hover{transform:translateY(-1px);box-shadow:0 14px 24px -10px rgba(91,61,245,.95)}
			.vo-btn.sec{color:#0f766e;background:linear-gradient(135deg,#ccfbf1,#cffafe)}.vo-btn.sec:hover{background:linear-gradient(135deg,#99f6e4,#a5f3fc);transform:translateY(-1px)}
			.vo-btn.gho{color:#475569;background:#fff;border:1.5px solid var(--line)}.vo-btn.gho:hover{border-color:#cbd5e1;background:#f8fafc}
			.vo-region{display:grid;gap:11px;margin-top:6px}
			.vo-r{display:grid;grid-template-columns:92px 1fr 62px;gap:12px;align-items:center;font-size:12px}
			.vo-r span{color:#475569;font-weight:600}
			.vo-r b{font-variant-numeric:tabular-nums;color:var(--ink);font-weight:750;text-align:right}
			.vo-r b small{color:#94a3b8;font-weight:600;font-size:10.5px}
			.vo-card .vo-bar{background:#eceffa;height:8px}
			.vo-alert{margin:10px 0 0;padding:9px 12px;border-radius:12px;background:#fff1f2;border:1px solid #fecdd3;color:#9f1239;font-size:11.5px;line-height:1.5}
			.vo-alert.warn{background:#fffbeb;border-color:#fde68a;color:#92400e}
			.vo-alert strong{display:block;font-size:12px}
			.vo-note{margin:10px 0 0;padding-top:10px;border-top:1px dashed var(--line);font-size:11px;color:var(--mut);line-height:1.55}
			.vo-usage{display:flex;align-items:center;gap:18px;margin-top:6px}
			.vo-donut{position:relative;width:104px;height:104px;flex:none}
			.vo-donut svg{width:100%;height:100%;transform:rotate(-90deg)}
			.vo-donut circle{fill:none;stroke-width:9;stroke-linecap:round}
			.vo-donut .bg{stroke:#eceffa}
			.vo-donut .fg{stroke:url(#vo-g2);stroke-dasharray:calc(var(--p)*2.64) 264;animation:vo-dash 1.4s .4s cubic-bezier(.2,.8,.2,1) both}
			.vo-donut .fg.warn{stroke:#f59e0b}.vo-donut .fg.bad{stroke:#ef4444}
			.vo-donut .mid{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1.2}
			.vo-donut .mid b{font-size:17px;font-weight:800;letter-spacing:-.02em}
			.vo-donut .mid small{font-size:9.5px;color:var(--mut);font-weight:600}
			.vo-ustats{flex:1;display:grid;gap:7px}
			.vo-ustats div{display:flex;justify-content:space-between;align-items:baseline;padding:6px 11px;border-radius:10px;background:linear-gradient(90deg,#f5f3ff,#ecfeff)}
			.vo-ustats small{font-size:10.5px;color:var(--mut);font-weight:600}
			.vo-ustats b{font-size:13px;font-weight:800;font-variant-numeric:tabular-nums}
			.vo-stack{display:flex;gap:2px;height:9px;margin-top:12px;border-radius:99px;overflow:hidden;background:#eceffa}
			.vo-stack i{display:block;width:var(--w);animation:vo-grow 1.2s .5s cubic-bezier(.2,.8,.2,1) both}
			.vo-legend{display:flex;flex-wrap:wrap;gap:4px 14px;margin-top:7px;font-size:11px;color:#475569}
			.vo-legend i{display:inline-block;width:8px;height:8px;border-radius:3px;margin-right:5px}
			.vo-table{width:100%;border-collapse:separate;border-spacing:0;margin-top:8px;font-size:11.5px}
			.vo-table th{text-align:left;padding:6px 8px;font-size:9.5px;letter-spacing:.12em;text-transform:uppercase;color:#8b5cf6;font-weight:700;border-bottom:1px solid var(--line)}
			.vo-table td{padding:6px 8px;border-bottom:1px solid #f1f3fa;color:#334155;font-variant-numeric:tabular-nums}
			.vo-table td:last-child,.vo-table th:last-child{text-align:right}
			.vo-src-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-top:4px}
			.vo-src{border-left:3px solid var(--sc,#e2e8f0);display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:8px;align-items:center;padding:7px 10px;border-radius:11px;background:#f8f9fd;border:1px solid #eef0f8;font-size:11.5px;animation:vo-pop .5s cubic-bezier(.2,.8,.2,1) both;animation-delay:calc(var(--n,0)*28ms + 600ms);transition:transform .2s,border-color .2s,background .2s}
			.vo-src:hover{transform:translateY(-2px);border-color:#cfc6ff;background:#f4f1ff}
			.vo-src .nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600;color:#334155}
			.vo-src .n{font-variant-numeric:tabular-nums;color:var(--mut);font-size:11px;white-space:nowrap}
			.vo-src .n b{color:var(--ink);font-size:12px}
			.vo-tl{list-style:none;margin:6px 0 0;padding:0;display:grid;gap:7px}
			.vo-tl li{display:flex;gap:9px;align-items:center;padding:8px 11px;border-radius:12px;background:#f8f9fd;border:1px solid #eef0f8;font-size:11.5px;line-height:1.35;color:#1e293b;margin:0;min-width:0;animation:vo-slide .55s cubic-bezier(.2,.8,.2,1) both;animation-delay:calc(var(--n,0)*110ms + 700ms)}
			.vo-tl li span:last-child{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
			.vo-tag{flex:none;padding:2px 9px;border-radius:99px;font-size:9.5px;font-weight:700;letter-spacing:.03em;white-space:nowrap}.vo-tag.t0{color:#5b21b6;background:#ede9fe}.vo-tag.t1{color:#0e7490;background:#cffafe}.vo-tag.t2{color:#be185d;background:#fce7f3}.vo-tag.t3{color:#b45309;background:#fef3c7}.vo-tag.t4{color:#047857;background:#d1fae5}.vo-tag.t5{color:#1d4ed8;background:#dbeafe}
			.vo-empty{padding:14px;border-radius:13px;background:#f8f9fd;border:1px dashed #d9def0;color:var(--mut);font-size:12px;text-align:center;margin-top:8px}
			dialog.vo-dlg{border:0;border-radius:22px;padding:22px 26px;max-width:620px;width:92vw;box-shadow:0 40px 80px -20px rgba(15,23,42,.55);font-family:inherit}
			dialog.vo-dlg::backdrop{background:rgba(10,14,36,.55);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}
			@media (max-width:1280px),(max-height:720px){
				html.wp-toolbar,body{overflow:auto}
				.vo{height:auto;overflow:visible}
				.vo-main{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
				.vo-kpis{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}
			}
			@media (max-width:900px){.vo-main{grid-template-columns:minmax(0,1fr)}.vo-top{flex-direction:column;align-items:flex-start}.vo-right{flex-wrap:wrap}}
			@media (prefers-reduced-motion:reduce){.vo *,.vo *:before,.vo *:after{animation:none!important;transition:none!important}}
		</style>

		<svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs>
			<linearGradient id="vo-g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#22d3ee"/><stop offset="1" stop-color="#7c5cff"/></linearGradient>
			<linearGradient id="vo-g2" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#22d3ee"/><stop offset=".55" stop-color="#8b5cf6"/><stop offset="1" stop-color="#ec4899"/></linearGradient>
		</defs></svg>

		<header class="vo-hero">
			<span class="vo-orb a"></span><span class="vo-orb b"></span><span class="vo-orb c"></span>
			<div class="vo-top">
				<div>
					<span class="vo-kicker"><i></i>Veng Haber · Otomasyon</span>
					<h1 class="vo-title">Oto Haber AI</h1>
					<p class="vo-sub">RSS kaynaklarından haber çeker, Claude ile yeniden yazar, kategoriye göre yayınlar. Saat başı çalışır (06:00–22:00).</p>
				</div>
				<div class="vo-right">
					<div class="vo-pills">
						<span class="vo-pill"><span class="vo-dot <?php echo $api_key && ! $has_api_error ? 'ok' : 'bad'; ?>"></span><?php echo $api_key ? ( $has_api_error ? 'API hatası var' : 'Claude bağlı' ) : 'API anahtarı yok'; ?></span>
						<span class="vo-pill">Sıradaki <b><?php echo $next_cron ? esc_html( date_i18n( 'H:i', $next_cron ) ) : '—'; ?></b></span>
						<span class="vo-pill">Son tarama <b><?php echo $last ? esc_html( substr( $last['time'], 11, 5 ) ) . ' · ' . intval( $last['created'] ) . ' yeni' : '—'; ?></b></span>
						<?php if ( $unmarked_by_author ) : ?>
							<button type="button" class="vo-pill" onclick="document.getElementById('vo-dlg').showModal()">Eski kayıtlar <b><?php echo esc_html( count( $unmarked_by_author ) ); ?></b></button>
						<?php endif; ?>
					</div>
					<div class="vo-ring" id="vo-ring" data-next="<?php echo (int) $next_cron; ?>">
						<svg viewBox="0 0 100 100" aria-hidden="true"><circle class="bg" cx="50" cy="50" r="42"/><circle class="fg" id="vo-ring-fg" cx="50" cy="50" r="42" style="stroke-dasharray:0 264"/></svg>
						<div class="mid"><b id="vo-cd">--:--</b><small>sonraki tarama</small></div>
					</div>
				</div>
			</div>
			<div class="vo-kpis">
				<div class="vo-kpi" style="--i:0;--k1:#38bdf8;--k2:#2563eb"><small>Bugün eklenen</small><strong><span style="margin:0;font-size:inherit;color:inherit;font-weight:inherit" data-count="<?php echo esc_attr( $dc['count'] ); ?>"><?php echo esc_html( $dc['count'] ); ?></span><span>/ <?php echo esc_html( VENG_OH_DAILY_CAP ); ?></span></strong><div class="vo-bar"><i style="--w:<?php echo esc_attr( $pct( $dc['count'], VENG_OH_DAILY_CAP ) ); ?>%"></i></div></div>
				<div class="vo-kpi" style="--i:1;--k1:#ef4444;--km:#facc15;--k2:#22c55e"><small>Kürt bölgesi</small><strong><span style="margin:0;font-size:inherit;color:inherit;font-weight:inherit" data-count="<?php echo esc_attr( $dc['kurdish'] ); ?>"><?php echo esc_html( $dc['kurdish'] ); ?></span><span>/ <?php echo esc_html( VENG_OH_KURDISH_DAILY_MIN ); ?> hedef</span></strong><div class="vo-bar"><i style="--w:<?php echo esc_attr( $pct( $dc['kurdish'], VENG_OH_KURDISH_DAILY_MIN ) ); ?>%"></i></div></div>
				<div class="vo-kpi" style="--i:2;--k1:#fb923c;--k2:#ec4899"><small>Bölge spor</small><strong><span style="margin:0;font-size:inherit;color:inherit;font-weight:inherit" data-count="<?php echo esc_attr( $dc['bolge_spor'] ?? 0 ); ?>"><?php echo esc_html( $dc['bolge_spor'] ?? 0 ); ?></span><span>/ <?php echo esc_html( VENG_OH_REGIONAL_SPORTS_DAILY_CAP ); ?></span></strong><div class="vo-bar"><i style="--w:<?php echo esc_attr( $pct( $dc['bolge_spor'] ?? 0, VENG_OH_REGIONAL_SPORTS_DAILY_CAP ) ); ?>%"></i></div></div>
				<div class="vo-kpi" style="--i:3;--k1:#c084fc;--k2:#d946ef"><small>Bu ay (tahmini)</small><strong>$<?php echo esc_html( number_format( $month['cost'], 2 ) ); ?><span>/ $<?php echo esc_html( number_format( $budget, 0 ) ); ?></span></strong><div class="vo-bar <?php echo esc_attr( $mclass ); ?>"><i style="--w:<?php echo esc_attr( $mpct ); ?>%"></i></div></div>
				<div class="vo-kpi" style="--i:4;--k1:#fbbf24;--k2:#f97316"><small>Toplam otomatik haber</small><strong><?php if ( null === $auto_post_count ) : ?>…<?php else : ?><span style="margin:0;font-size:inherit;color:inherit;font-weight:inherit" data-count="<?php echo esc_attr( $auto_post_count ); ?>" data-fmt="1"><?php echo esc_html( number_format_i18n( $auto_post_count ) ); ?></span><?php endif; ?></strong><span class="vo-sm"><?php echo null === $auto_post_count ? 'arka planda hesaplanıyor' : 'yayında'; ?></span></div>
			</div>
		</header>

		<div class="vo-main">
			<div class="vo-col">
				<section class="vo-card" style="--i:0;--c1:#8b5cf6;--c2:#ec4899">
					<h2><span class="vo-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/></svg></span>Ayarlar</h2>
					<p class="vo-desc">Claude bağlantısı ve aylık harcama sınırı.</p>
					<form method="post">
						<?php wp_nonce_field( 'veng_oh_settings' ); ?>
						<div class="vo-field">
							<label for="veng_oh_anthropic_api_key">Claude (Anthropic) API anahtarı</label>
							<input type="password" id="veng_oh_anthropic_api_key" name="veng_oh_anthropic_api_key" value="<?php echo esc_attr( $api_key ); ?>" placeholder="sk-ant-..." autocomplete="off" />
							<p class="vo-hint"><?php if ( $api_key ) : ?><span class="vo-ok">✓ Kayıtlı</span> — yeniden yazma aktif.<?php else : ?><span class="vo-no">✗ Kayıtlı değil</span> — haberler ham özetle ekleniyor!<?php endif; ?></p>
						</div>
						<div class="vo-row">
							<div class="vo-field">
								<label for="veng_oh_monthly_budget">Aylık bütçe ($)</label>
								<input type="number" step="1" min="1" id="veng_oh_monthly_budget" name="veng_oh_monthly_budget" value="<?php echo esc_attr( veng_oh_monthly_budget() ); ?>" />
							</div>
							<p class="vo-hint" style="margin-top:22px;">Tahmini harcama bu rakama ulaşınca yeni haber üretimi ay sonuna kadar durur. Console'daki harcama sınırını da ayrıca koy.</p>
						</div>
						<div class="vo-row">
							<div class="vo-field">
								<label for="veng_oh_rewrite_model">Yazım modeli</label>
								<select id="veng_oh_rewrite_model" name="veng_oh_rewrite_model">
									<option value="haiku" <?php selected( get_option( 'veng_oh_rewrite_model', 'haiku' ), 'haiku' ); ?>>Haiku (ucuz, önerilen)</option>
									<option value="sonnet" <?php selected( get_option( 'veng_oh_rewrite_model', 'haiku' ), 'sonnet' ); ?>>Sonnet (~3 kat pahalı, daha iyi yazım)</option>
								</select>
							</div>
						</div>
						<div class="vo-btns">
							<button type="submit" name="veng_oh_save_settings" class="vo-btn pri">Ayarları kaydet</button>
							<button type="submit" name="veng_oh_run_now" class="vo-btn sec">Şimdi çalıştır</button>
															<button type="submit" name="veng_oh_repair_start" class="vo-btn gho" onclick="return confirm('<?php echo esc_js( VENG_OH_REPAIR_SINCE ); ?> tarihinden beri ham özetle taslakta kalan haberler Claude ile yeniden yazılıp yayınlanacak. Kredi harcar. Başlatılsın mı?');">Taslak haberleri yeniden yaz<?php echo null === $repair_count ? '' : ' (' . (int) $repair_count . ')'; ?></button>
							
							<button type="submit" name="veng_oh_reset_daily_count" class="vo-btn gho" onclick="return confirm('Bugünkü sayaç (toplam + Kürt/Dünya/Diğer dağılımı) sıfırlanacak. Yazı silinmez, sadece sayaç. Emin misin?');">Sayacı sıfırla</button>
							<?php $sputnik = veng_oh_stats_cache_get( 'veng_oh_sputnik_count' ); ?>
							<?php if ( $sputnik && $sputnik['count'] > 0 ) : ?>
								<button type="submit" name="veng_oh_delete_sputnik_posts" class="vo-btn gho" onclick="return confirm('<?php echo esc_js( number_format_i18n( $sputnik['count'] ) ); ?> Sputnik kaynaklı haber çöpe taşınacak (kalıcı silinmez, Çöp Kutusu\'ndan geri alınabilir). Emin misin?' );">Sputnik çöpe (<?php echo esc_html( number_format_i18n( $sputnik['count'] ) ); ?>)</button>
							<?php endif; ?>
						</div>
						<?php if ( ! empty( $repair_stats ) && ( ! empty( $repair_stats['done'] ) || ! empty( $repair_stats['failed'] ) || ! empty( $repair_stats['note'] ) ) ) : ?>
							<p class="vo-hint">Yeniden yazım: <b><?php echo (int) ( $repair_stats['done'] ?? 0 ); ?></b> tamamlandı, <b><?php echo (int) ( $repair_stats['failed'] ?? 0 ); ?></b> başarısız<?php echo ! empty( $repair_stats['note'] ) ? ' — ' . esc_html( $repair_stats['note'] ) : ''; ?>.</p>
						<?php endif; ?>
					</form>
				</section>

				<section class="vo-card" style="--i:1;--c1:#10b981;--c2:#22d3ee">
					<h2><span class="vo-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg></span>Durum <em>BUGÜN</em></h2>
					<p class="vo-desc">Günlük sınıra ve bölge hedeflerine göre ilerleme.</p>
					<?php if ( $has_api_error ) : ?>
						<div class="vo-alert"><strong>Son API hatası · <?php echo esc_html( $last_api_error['time'] ); ?></strong><?php echo esc_html( mb_substr( $last_api_error['reason'], 0, 150 ) ); ?></div>
					<?php endif; ?>
					<div class="vo-region">
						<?php foreach ( $regions as $ri => $rg ) : ?>
							<div class="vo-r">
								<span><?php echo esc_html( $rg[0] ); ?></span>
								<div class="vo-bar"><i style="--w:<?php echo esc_attr( $pct( $rg[1], $rg[2] ) ); ?>%;--k1:<?php echo esc_attr( $rcol[ $ri ][0] ); ?>;--k2:<?php echo esc_attr( $rcol[ $ri ][1] ); ?>;<?php echo $rcol[ $ri ][2] ? '--km:' . esc_attr( $rcol[ $ri ][2] ) . ';' : ''; ?>"></i></div>
								<b><?php echo esc_html( $rg[1] ); ?> <small>/ <?php echo esc_html( $rg[2] ); ?></small></b>
							</div>
						<?php endforeach; ?>
					</div>
					<p class="vo-note">Kürt bölgesi hedefi alt sınır, Dünya tavandır. Bölge spor, günlük sınırın dışında ek haktır. Turda en fazla <?php echo esc_html( VENG_OH_RUN_CAP ); ?> haber.</p>
				</section>
			</div>

			<div class="vo-col">
				<section class="vo-card" style="--i:2;--c1:#f59e0b;--c2:#ef4444">
					<h2><span class="vo-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v10M9.5 9.5h4a1.5 1.5 0 010 3h-3a1.5 1.5 0 000 3h4"/></svg></span>Claude kullanımı <em>SON 7 GÜN</em></h2>
					<?php veng_oh_render_usage(); ?>
				</section>

				<section class="vo-card" style="--i:3;--c1:#06b6d4;--c2:#3b82f6">
					<h2><span class="vo-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.5 2.5 4.5-5"/></svg></span>Son taramada seçilenler</h2>
					<?php if ( $sel_show ) : ?>
						<ul class="vo-tl">
							<?php foreach ( $sel_show as $n => $line ) : ?>
								<?php
								$is_sp = false !== strpos( $line, 'bölge spor' );
								if ( preg_match( '/^Seçildi \((?:bölge spor, )?\d+ kaynak: (.*?)\): (.*)$/u', $line, $sm ) ) {
									$tag = $sm[1];
									$ttl = $sm[2];
								} else {
									$tag = 'Seçildi';
									$ttl = $line;
								}
								?>
								<li style="--n:<?php echo (int) $n; ?>"><span class="vo-tag t<?php echo (int) ( abs( crc32( $tag ) ) % 6 ); ?>"><?php echo esc_html( ( $is_sp ? 'Spor · ' : '' ) . $tag ); ?></span><span title="<?php echo esc_attr( $ttl ); ?>"><?php echo esc_html( $ttl ); ?></span></li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<div class="vo-empty">Son taramada yeni haber seçilmedi.</div>
					<?php endif; ?>
				</section>
			</div>

			<div class="vo-col" style="grid-template-rows:minmax(0,1fr)">
				<section class="vo-card" style="--i:4;--c1:#ec4899;--c2:#f97316">
					<h2><span class="vo-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12a7 7 0 017 7M5 5a14 14 0 0114 14"/><circle cx="6" cy="18" r="1.4"/></svg></span>Kaynaklar <em><?php echo esc_html( count( $known_sources ) ); ?></em></h2>
					<p class="vo-desc">Bugün yayınlanan / son taramada bulunan aday.</p>
					<div class="vo-src-grid">
						<?php foreach ( $known_sources as $n => $src ) : ?>
							<?php
							$err  = ! empty( $cand_by_src[ $src . '|err' ] );
							$cand = $cand_by_src[ $src ] ?? null;
							$pubd = (int) ( $source_counts[ $src ] ?? 0 );
							$dot  = $err ? 'bad' : ( $pubd > 0 ? 'ok' : ( $cand ? 'mid' : '' ) );
							$sc   = array( 'bad' => '#ef4444', 'ok' => '#10b981', 'mid' => '#f59e0b', '' => '#e2e8f0' )[ $dot ];
							$etip = $err && ! empty( $feed_errors[ $src ] ) ? $src . ' — ' . $feed_errors[ $src ] : $src;
							?>
							<div class="vo-src" style="--n:<?php echo (int) $n; ?>;--sc:<?php echo esc_attr( $sc ); ?>" title="<?php echo esc_attr( $etip ); ?>">
								<span class="vo-dot <?php echo esc_attr( $dot ); ?>"></span>
								<span class="nm" title="<?php echo esc_attr( $src ); ?>"><?php echo esc_html( $src ); ?></span>
								<span class="n"><b><?php echo esc_html( $source_counts[ $src ] ?? 0 ); ?></b> / <?php echo $err ? '<span style="color:#be123c;">hata</span>' : esc_html( null === $cand ? '-' : $cand ); ?></span>
							</div>
						<?php endforeach; ?>
					</div>
				</section>
			</div>
		</div>

		<?php if ( $unmarked_by_author ) : ?>
			<dialog class="vo-dlg" id="vo-dlg">
				<h2 style="margin:0 0 4px;font-size:16px;">Botun işaretlemediği yazılar</h2>
				<p class="vo-desc">"Otomatik haber" etiketi taşımayan yazılar: elle yazılmış ya da eski sistemden kalma olabilir. Otomatik silinmez.</p>
				<table class="vo-table">
					<thead><tr><th>Yazar</th><th>Adet</th><th>En eski</th><th>En yeni</th></tr></thead>
					<tbody>
						<?php foreach ( $unmarked_by_author as $row ) : $user = get_userdata( $row->post_author ); ?>
							<tr>
								<td><?php echo $user ? esc_html( $user->display_name ) . ' (ID ' . intval( $row->post_author ) . ')' : 'Kullanıcı yok (ID ' . intval( $row->post_author ) . ')'; ?></td>
								<td><?php echo intval( $row->cnt ); ?></td>
								<td><?php echo esc_html( substr( $row->oldest, 0, 10 ) ); ?></td>
								<td><?php echo esc_html( substr( $row->newest, 0, 10 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<form method="dialog" style="margin-top:14px;text-align:right;"><button class="vo-btn pri">Kapat</button></form>
			</dialog>
		<?php endif; ?>

		<script>
		(function(){
			var root=document.querySelector('.vo');if(!root)return;
			var reduce=window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			root.querySelectorAll('[data-count]').forEach(function(el){
				var to=parseFloat(el.getAttribute('data-count'))||0,fmt=el.getAttribute('data-fmt');
				if(reduce||to===0)return;
				var t0=null,dur=1100;
				function f(v){return fmt?Math.round(v).toLocaleString('tr-TR'):String(Math.round(v));}
				function step(ts){if(!t0)t0=ts;var p=Math.min(1,(ts-t0)/dur),e=1-Math.pow(1-p,3);el.textContent=f(to*e);if(p<1)requestAnimationFrame(step);}
				el.textContent=f(0);requestAnimationFrame(step);
			});
			root.querySelectorAll('.vo-card').forEach(function(c){
				c.addEventListener('mousemove',function(e){var r=c.getBoundingClientRect();c.style.setProperty('--mx',(e.clientX-r.left)+'px');c.style.setProperty('--my',(e.clientY-r.top)+'px');});
			});
			var ring=document.getElementById('vo-ring'),cd=document.getElementById('vo-cd'),fg=document.getElementById('vo-ring-fg');
			var next=ring?parseInt(ring.getAttribute('data-next'),10):0;
			function tick(){
				if(!next){cd.textContent='--:--';return;}
				var left=Math.max(0,next-Math.floor(Date.now()/1000));
				var m=Math.floor(left/60),s=left%60;
				cd.textContent=(m<10?'0':'')+m+':'+(s<10?'0':'')+s;
				var frac=Math.max(0,Math.min(1,1-left/3600));
				fg.style.strokeDasharray=(frac*264)+' 264';
			}
			tick();setInterval(tick,1000);
		})();
		</script>
	</div>
	<?php
}
