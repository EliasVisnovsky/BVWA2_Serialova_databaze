<?php
declare(strict_types=1);

// Include database connection, authentication, and layout templates
require __DIR__ . '/php/db.php';
require __DIR__ . '/php/auth.php';
require __DIR__ . '/php/layout.php';

// Retrieve current logged-in user session data
$uzivatel = prihlaseny_uzivatel($pdo);

// ---------- KATALOG Z NAŠÍ DATABÁZE: hledání podle názvu, filtr podle žánru, řazení ----------
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$q = mb_substr($q, 0, 100, 'UTF-8');
$zanrId = filter_var($_GET['zanr'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

// Povolené způsoby řazení (do SQL se dostane jen text odsud, nikdy hodnota z URL)
$razeni = [
    'name'   => ['Name A-Z', 's.nazev COLLATE NOCASE ASC'],
    'rating' => ['Rating',   'prumer DESC, pocet DESC, s.nazev COLLATE NOCASE ASC'],
    'year'   => ['Year',     's.rok_vydani DESC, s.nazev COLLATE NOCASE ASC'],
];
$razeniKlic = (is_string($_GET['razeni'] ?? null) && isset($razeni[$_GET['razeni']])) ? $_GET['razeni'] : 'name';

$uid = $uzivatel ? (int)$uzivatel['id'] : 0;
$sql = 'SELECT s.id, s.nazev, s.rok_vydani, s.plakat_url, s.pocet_serii, s.pocet_epizod,
               AVG(h.pocet_hvezd) AS prumer, COUNT(h.id) AS pocet,
               (SELECT w.stav FROM watchlist w WHERE w.serial_id = s.id AND w.uzivatel_id = :uid1) AS stav,
               (SELECT m.pocet_hvezd FROM hodnoceni m WHERE m.serial_id = s.id AND m.uzivatel_id = :uid2) AS moje
          FROM serialy s
          LEFT JOIN hodnoceni h ON h.serial_id = s.id
         WHERE (:q1 = \'\' OR s.nazev LIKE :q2 ESCAPE \'\\\')
           AND (:z1 = 0 OR EXISTS (SELECT 1 FROM serialy_zanry sz WHERE sz.serial_id = s.id AND sz.zanr_id = :z2))
         GROUP BY s.id
         ORDER BY ' . $razeni[$razeniKlic][1] . '
         LIMIT 60';
$stmt = $pdo->prepare($sql);
// Čísla se musí předat jako INT: execute([...]) posílá všechno jako text a v SQLite '0' = 0 neplatí (katalog by byl prázdný).
$stmt->bindValue(':uid1', $uid, PDO::PARAM_INT);
$stmt->bindValue(':uid2', $uid, PDO::PARAM_INT);
$stmt->bindValue(':q1', $q);
$stmt->bindValue(':q2', '%' . addcslashes($q, '%_\\') . '%');   // % a _ v hledaném textu nejsou zástupné znaky
$stmt->bindValue(':z1', $zanrId, PDO::PARAM_INT);
$stmt->bindValue(':z2', $zanrId, PDO::PARAM_INT);
$stmt->execute();
$katalog = $stmt->fetchAll();

$zanryKatalogu = $pdo->query(
    'SELECT z.id, z.nazev FROM zanry z WHERE EXISTS (SELECT 1 FROM serialy_zanry sz WHERE sz.zanr_id = z.id) ORDER BY z.nazev COLLATE NOCASE'
)->fetchAll();

// Render the page header with title and navigation state
hlavicka('Katalog seriálů', $uzivatel, 'katalog');
?>
<style>
    /* Hero Section Styles*/
    .brutal-hero { 
        overflow: hidden; 
        width: 100%; 
        height: 100vh; 
        display: flex; 
        justify-content: center; 
        align-items: center; 
        background-color: #000000;
        position: relative; 
        z-index: 50; 
        padding: 130px 4vw 4vw 4vw; 
    }
    .hero-content { 
        width: 100%; 
        height: 100%; 
        z-index: 2; 
    }
    .hero-ascii-gif {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    /* Parallax Scroll Animation Styles (TOP 5 Section) */
    .hero-wrapper { width: 100%; height: 100vh; position: relative; overflow: hidden; z-index: 10; background-color: #000; }
    .backdrop-container { position: absolute; inset: 0; z-index: 1; pointer-events: none; background-color: #000; }
    .backdrop-layer { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity 0.85s cubic-bezier(0.2, 0.8, 0.2, 1); }
    .backdrop-layer.active { opacity: 1; }
    .vignette-overlay { position: absolute; inset: 0; z-index: 2; background-color: rgba(0, 0, 0, 0.4); }
    
    .shows-stack { position: absolute; left: 4vw; right: 4vw; top: 340px; display: flex; flex-direction: column; z-index: 20; }
    .show-row-wrapper { display: grid; grid-template-rows: 1fr; transition: grid-template-rows 0.5s cubic-bezier(0.2, 0.8, 0.2, 1); }
    .show-row-wrapper.collapsed { grid-template-rows: 0fr; pointer-events: none; }
    .show-row-inner { overflow: hidden; min-height: 0; }
    
    /* Row styling with adjusted padding to prevent text cutoff */
    .show-row { display: flex; justify-content: space-between; align-items: flex-end; padding: 35px 0; border-bottom: 2px solid rgba(255, 255, 255, 0.95); cursor: pointer; }
    .show-row.inactive .show-num, .show-row.inactive .show-name { opacity: 0.35; transition: opacity 0.3s ease; }
    .show-row.active .show-num, .show-row.active .show-name { opacity: 1; transition: opacity 0.3s ease; }

    @media (max-width: 600px) {
        .brutal-hero { padding: 130px 0 0 0; } /* Na mobilu přes celou šířku bez bočních okrajů */
        .shows-stack { top: 160px; }
        .show-row { padding: 12px 0; }
    }
</style>

<section class="brutal-hero" id="brutal-hero">
    <div class="hero-content">
        <img src="images/ascii.gif" alt="ASCII Art" class="hero-ascii-gif">
    </div>
</section>

<div class="hero-wrapper" id="hero-wrapper">
    <div class="backdrop-container" id="backdrop-container"><div class="vignette-overlay"></div></div>
    <main>
        <div class="absolute left-[4vw] top-[300px] max-[600px]:top-[120px] text-base max-[600px]:text-[13px] font-bold tracking-widest uppercase z-20 text-white gsap-row">TOP TV SHOWS</div>
        <div class="shows-stack" id="shows-stack"></div>
    </main>
</div>

<!-- CATALOG: seriály z naší databáze s hodnocením uživatelů (hledání, žánr, řazení) -->
<section class="relative z-20 bg-epilogBg pt-24 pb-10 px-[4vw] shadow-[0_-30px_60px_rgba(0,0,0,0.5)]" id="catalog">
    <h2 class="text-[clamp(60px,10vw,150px)] font-black tracking-tighter uppercase leading-none mb-12">CATALOG</h2>

    <form method="GET" action="index.php#catalog" class="flex flex-wrap items-center gap-5 sm:gap-8 mb-12 text-sm">
        <div class="flex items-center gap-3">
            <label for="kat-q" class="hidden sm:block uppercase">Search</label>
            <input type="search" id="kat-q" name="q" maxlength="100" value="<?= h($q) ?>" placeholder="Show title"
                   class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium select-text">
        </div>
        <div class="flex items-center gap-3">
            <label for="kat-zanr" class="hidden sm:block uppercase">Genre</label>
            <select id="kat-zanr" name="zanr" class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium">
                <option value="0" class="bg-epilogCard">All</option>
                <?php foreach ($zanryKatalogu as $z): ?>
                    <option value="<?= (int)$z['id'] ?>" class="bg-epilogCard"<?= $zanrId === (int)$z['id'] ? ' selected' : '' ?>><?= h($z['nazev']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex items-center gap-3">
            <label for="kat-razeni" class="uppercase">Sort By:</label>
            <select id="kat-razeni" name="razeni" class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium">
                <?php foreach ($razeni as $klic => [$popisek]): ?>
                    <option value="<?= h($klic) ?>" class="bg-epilogCard"<?= $razeniKlic === $klic ? ' selected' : '' ?>><?= h($popisek) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="tl tl-primarni">Apply</button>
        <?php if ($q !== '' || $zanrId > 0 || $razeniKlic !== 'name'): ?>
            <a class="tl-odkaz text-xs" href="index.php#catalog">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (!$katalog): ?>
        <p class="text-white/50 pb-10">Nothing found. Try a different title or genre.</p>
    <?php else: ?>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-x-[3vw] gap-y-10">
            <?php foreach ($katalog as $k): ?>
                <a class="flex flex-col gap-3 text-white group" href="serial.php?id=<?= (int)$k['id'] ?>">
                    <div class="w-full rounded-md overflow-hidden bg-epilogCard shadow-lg relative aspect-[2/3] transition-shadow duration-300 group-hover:shadow-[0_20px_40px_rgba(0,0,0,0.7)]">
                        <?= plakat_html($k, 'w-full h-full object-cover block transition-transform duration-500 group-hover:scale-105') ?>
                        <?php if ($k['stav']): ?>
                            <span class="absolute left-2 top-2 bg-white text-epilogBg text-[11px] font-bold uppercase px-2 py-0.5"><?= h(STAVY_WATCHLISTU[$k['stav']] ?? '') ?></span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="font-bold leading-tight"><?= h($k['nazev']) ?> <span class="font-light text-sm opacity-70"><?= h((string)$k['rok_vydani']) ?></span></div>
                        <div class="text-sm text-white/60 mt-1">
                            <?php if ((int)$k['pocet'] > 0): ?>
                                ★ <?= cislo_cs((float)$k['prumer']) ?> <span class="text-white/40">(<?= (int)$k['pocet'] ?>)</span>
                            <?php else: ?>
                                Not rated yet
                            <?php endif; ?>
                            <?php if ($k['moje']): ?> · <span class="text-white">my <?= (int)$k['moje'] ?>★</span><?php endif; ?>
                        </div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="relative z-20 bg-epilogBg min-h-screen pt-24 pb-40 px-[4vw] explore-section" id="explore-section" x-data="exploreApp()">
    
    <h2 class="text-[clamp(60px,10vw,150px)] font-black tracking-tighter uppercase leading-none mb-12 explore-title">EXPLORE</h2>
    
    <!-- Filter Controls Bar -->
    <div class="flex flex-wrap items-center gap-5 sm:gap-8 mb-16 text-sm filters-bar">
        <div class="uppercase font-medium tracking-widest text-white/50">FILTER:</div>
        
        <div class="flex items-center gap-3">
            <label class="hidden sm:block uppercase">Genre</label>
            <select x-model="filters.genre" class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium">
                <option value="all" class="bg-epilogCard">All</option>
                <template x-for="genre in availableGenres"><option :value="genre.toLowerCase()" x-text="genre" class="bg-epilogCard"></option></template>
            </select>
        </div>
        
        <div class="flex items-center gap-3">
            <label class="hidden sm:block uppercase">Release Date:</label>
            <select x-model="filters.date" class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium">
                <option value="all" class="bg-epilogCard">All Time</option>
                <option value="2020" class="bg-epilogCard">2020s</option>
                <option value="2010" class="bg-epilogCard">2010s</option>
                <option value="older" class="bg-epilogCard">Older</option>
            </select>
        </div>
        
        <div class="flex items-center gap-3 ml-auto">
            <label class="uppercase">Sort By:</label>
            <select x-model="filters.sort" class="bg-transparent border border-white/20 text-white py-2 px-4 rounded outline-none font-medium">
                <option value="name" class="bg-epilogCard">Name A-Z</option>
                <option value="newest" class="bg-epilogCard">Newest</option>
            </select>
        </div>
    </div>

    <!-- Shows Grid Layout -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-x-[3vw] gap-y-10 xl:gap-y-16 explore-grid" id="explore-grid">
        <template x-for="show in filteredShows" :key="show.id">
            <a class="explore-card flex flex-col gap-4 text-white group cursor-pointer" :href="'serial.php?api_id=' + show.id">
                <div class="flex justify-between items-start gap-2">
                    <span class="text-base lg:text-xl font-bold leading-tight tracking-wide">
                        <span x-text="show.name"></span><br>
                        <span class="font-light text-sm opacity-70" x-text="show.premiered ? show.premiered.substring(0,4) : ''"></span>
                    </span>
                </div>
                <div class="w-full rounded-md overflow-hidden bg-epilogCard shadow-lg transition-shadow duration-400 group-hover:shadow-[0_20px_40px_rgba(0,0,0,0.7)] relative aspect-[2/3]">
                    <img :src="poster(show)" 
                         loading="lazy" alt="Poster"
                         class="w-full h-full object-cover block transition-all duration-700 ease-out group-hover:scale-105 group-hover:brightness-110">
                </div>
            </a>
        </template>
    </div>
</section>

<!-- JavaScript for GSAP Animations and Alpine.js Data Fetching -->
<script>
    gsap.from(".hero-ascii-gif", { opacity: 0, duration: 0.5, ease: "power2.out" });
    gsap.from(".nav-element", { opacity: 0, duration: 0.4, ease: "power2.out" });

    gsap.to(".hero-content", { 
        scrollTrigger: { trigger: "#brutal-hero", start: "top top", end: "bottom top", scrub: true }, 
        y: -100, 
        opacity: 0 
    });

    // Static dataset for the interactive TOP 5 scroll section
    const TOP_SHOWS = [
        { num: "01.", title: "Breaking Bad", image: "images/breakingbad.jpg" },
        { num: "02.", title: "The Sopranos", image: "images/sopranos.avif" },
        { num: "03.", title: "Chernobyl", image: "images/chernobyl.jpg" },
        { num: "04.", title: "Narcos", image: "images/narcos.jpeg" },
        { num: "05.", title: "Succession", image: "images/succession.jpg" }
    ];

    const heroWrapper = document.getElementById('hero-wrapper');
    if (heroWrapper && TOP_SHOWS.length > 0) {
        let currentIndex = 0; const scrollDistance = 4000; 
        
        // Dynamically prepend backdrop image layers
        [...TOP_SHOWS].reverse().forEach((show, revIdx) => {
            const idx = TOP_SHOWS.length - 1 - revIdx;
            const img = document.createElement('img');
            img.className = `backdrop-layer ${idx === 0 ? 'active' : ''}`; img.id = `backdrop-${idx}`; img.src = show.image; 
            document.getElementById('backdrop-container').prepend(img);
        });

        // Generate stacked list rows for TOP 5 shows
        TOP_SHOWS.forEach((show, idx) => {
            const wrapper = document.createElement('div'); wrapper.className = `show-row-wrapper ${idx === 0 ? 'active-slot gsap-row' : 'gsap-row'}`; wrapper.id = `row-wrapper-${idx}`;
            
            wrapper.innerHTML = `<div class="show-row-inner"><div class="show-row ${idx === 0 ? 'active' : 'inactive'}" id="row-${idx}"><div class="flex items-baseline gap-2 sm:gap-6 w-full"><span class="show-num font-black text-xl sm:text-[clamp(22px,3vw,42px)] text-white shrink-0">${show.num}</span><span class="show-name font-black text-3xl sm:text-[clamp(36px,5.2vw,85px)] uppercase text-white">${show.title}</span></div></div></div>`;

            // Smooth scroll navigation trigger on row click
            wrapper.addEventListener('click', () => { 
                let targetScroll = window.innerHeight + (scrollDistance / (TOP_SHOWS.length - 1)) * idx;
                gsap.to(window, { scrollTo: targetScroll, duration: 1, ease: "power2.inOut" });
            });
            document.getElementById('shows-stack').appendChild(wrapper);
        });

        // GSAP ScrollTrigger configuration for pinning and syncing active indices
        ScrollTrigger.create({
            trigger: "#hero-wrapper", start: "top top", end: `+=${scrollDistance}`, pin: true, pinSpacing: true,
            onUpdate: (self) => {
                let newIndex = Math.round(self.progress * (TOP_SHOWS.length - 1));
                if (newIndex !== currentIndex) {
                    currentIndex = newIndex;
                    document.querySelectorAll('.backdrop-layer').forEach((layer, idx) => layer.classList.toggle('active', idx === currentIndex));
                    TOP_SHOWS.forEach((_, idx) => {
                        document.getElementById(`row-wrapper-${idx}`).classList.toggle('collapsed', idx < currentIndex);
                        document.getElementById(`row-${idx}`).classList.toggle('active', idx === currentIndex);
                        document.getElementById(`row-${idx}`).classList.toggle('inactive', idx !== currentIndex);
                    });
                }
            }
        });
        gsap.from(".gsap-row", { scrollTrigger: { trigger: "#hero-wrapper", start: "top 70%" }, y: 40, opacity: 0, duration: 0.8, stagger: 0.1, ease: "power3.out" });
        ScrollTrigger.refresh();
    }

    gsap.from(".explore-title, .filters-bar", { scrollTrigger: { trigger: ".explore-section", start: "top 75%" }, y: 60, opacity: 0, duration: 0.8, stagger: 0.2, ease: "back.out(1.5)" });

    // Alpine.js data component for catalog items and API filtering
    document.addEventListener('alpine:init', () => {
        Alpine.data('exploreApp', () => ({
            exploreData: [], availableGenres: [], filters: { genre: 'all', date: 'all', sort: 'name' },
            // Náhrada za chybějící plakát (služba via.placeholder.com už neexistuje, proto vlastní SVG)
            poster(show) {
                if (show.image) return show.image.original || show.image.medium;
                return 'data:image/svg+xml;utf8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="400" height="600"><rect width="400" height="600" fill="#1a1a1a"/><text x="200" y="300" fill="#555" font-family="sans-serif" font-size="32" font-weight="bold" text-anchor="middle">NO IMAGE</text></svg>');
            },
            async init() {
                try {
                    const response = await fetch('https://api.tvmaze.com/shows');
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    this.exploreData = (await response.json()).slice(0, 100);
                    const genresSet = new Set(); this.exploreData.forEach(s => (s.genres || []).forEach(g => genresSet.add(g))); this.availableGenres = Array.from(genresSet).sort();
                    
                    this.$nextTick(() => { gsap.fromTo(".explore-card", { y: 80, opacity: 0 }, { scrollTrigger: { trigger: ".explore-section", start: "top 50%" }, y: 0, opacity: 1, duration: 0.6, stagger: 0.05, ease: "back.out(1.2)" }); });
                } catch(e) { console.error("Chyba API Explore:", e); }
            },
            get filteredShows() {
                let filtered = this.exploreData.filter(show => {
                    if (this.filters.genre !== 'all' && !(show.genres || []).map(g => g.toLowerCase()).includes(this.filters.genre)) return false;
                    const year = show.premiered ? parseInt(show.premiered.substring(0,4)) : 0;
                    if (this.filters.date === '2020' && (year < 2020 || year >= 2030)) return false;
                    if (this.filters.date === '2010' && (year < 2010 || year >= 2020)) return false;
                    if (this.filters.date === 'older' && year >= 2010) return false; return true;
                });
                
                if (this.filters.sort === 'name') filtered.sort((a,b) => a.name.localeCompare(b.name));
                else if (this.filters.sort === 'newest') filtered.sort((a,b) => new Date(b.premiered || 0) - new Date(a.premiered || 0));
                return filtered;
            }
        }));
    });
</script>

<?php 
// Render the standard page footer
paticka(); 
?>
