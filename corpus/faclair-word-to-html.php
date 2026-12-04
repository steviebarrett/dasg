<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
require_once __DIR__.'/../includes/include.php';


if (!defined('DASG_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * Faclair Word -> Forms/Senses HTML converter (proof of concept)
 *
 * Usage:
 *   php faclair-word-to-html.php entryWeb.docx output-dir
 *
 * Produces:
 *   output-dir/forms.html
 *   output-dir/senses.html
 *   output-dir/warnings.txt
 *
 * No third-party library required: reads OOXML directly with ZipArchive + DOM.
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php {$argv[0]} input.docx [output-dir]\n");
    exit(2);
}
$input = $argv[1];
$outDir = $argv[2] ?? dirname($input);

$dbh = new PDO(
    'mysql:host=localhost;dbname=' . FACLAIR_DB_NAME . ';charset=utf8mb4',
    FACLAIR_DB_USER,
    FACLAIR_DB_PASSWORD,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    throw new RuntimeException("Cannot create $outDir");
}
}

final class Run {
    public function __construct(
        public string $text,
        public bool $bold = false,
        public bool $italic = false,
        public bool $smallCaps = false,
        public bool $highlight = false,
        public ?string $href = null,
    ) {}
}
final class Para {
    /** @param Run[] $runs */
    public function __construct(public array $runs) {}
    public function text(): string { return trim(implode('', array_map(fn($r) => $r->text, $this->runs))); }
    public function isBlank(): bool { return $this->text() === ''; }
}

function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'); }
function norm(string $s): string { return preg_replace('/\s+/u', ' ', trim($s)) ?? trim($s); }
function hasEl(DOMXPath $xp, DOMNode $ctx, string $q): bool { return $xp->query($q, $ctx)->length > 0; }

/** @return Para[] */
function readDocx(string $path): array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException("Cannot open $path");
    $xml = $zip->getFromName('word/document.xml');
    $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
    if ($xml === false) throw new RuntimeException('word/document.xml missing');

    $rels = [];
    if ($relsXml !== false) {
        $rd = new DOMDocument(); $rd->loadXML($relsXml);
        foreach ($rd->getElementsByTagName('Relationship') as $r) {
            $rels[$r->getAttribute('Id')] = $r->getAttribute('Target');
        }
    }
    $d = new DOMDocument(); $d->preserveWhiteSpace = true; $d->loadXML($xml);
    $xp = new DOMXPath($d);
    $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $xp->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

    $paras = [];
    foreach ($xp->query('//w:body/w:p') as $p) {
        $runs = [];
        // Runs can be direct children or inside hyperlinks.
        foreach ($xp->query('.//w:r', $p) as $r) {
            $txt = '';
            foreach ($xp->query('.//w:t|.//w:tab|.//w:br', $r) as $n) {
                $txt .= match ($n->localName) { 'tab' => "\t", 'br' => "\n", default => $n->textContent };
            }
            if ($txt === '') continue;
            $parent = $r->parentNode;
            $href = null;
            if ($parent instanceof DOMElement && $parent->localName === 'hyperlink') {
                $rid = $parent->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                if ($rid && isset($rels[$rid])) $href = $rels[$rid];
            }
            $runs[] = new Run(
                $txt,
                hasEl($xp, $r, './w:rPr/w:b[not(@w:val="0")]'),
                hasEl($xp, $r, './w:rPr/w:i[not(@w:val="0")]'),
                hasEl($xp, $r, './w:rPr/w:smallCaps[not(@w:val="0")]'),
                hasEl($xp, $r, './w:rPr/w:highlight[not(@w:val="none")]'),
                $href
            );
        }
        $paras[] = new Para($runs);
    }
    $zip->close();
    return $paras;
}

/** Corpus IDs are metadata regardless of their position in a citation. */
function anywhereCorpusMarker(string $s): ?string {
    if (preg_match('/\[#?([0-9]+)\]/u', $s, $m)) return '#'.$m[1];
    if (preg_match('/\[(https?:\/\/[^\]]+)\]/u', $s, $m)) return $m[1];
    return null;
}

function stripMarker(string $s): array {
    if (($id = anywhereCorpusMarker($s)) !== null) {
        return [trim(preg_replace('/\s*\[(?:#?'.preg_quote(ltrim($id, '#'), '/').')\]\s*/u', ' ', $s, 1)), $id];
    }
    if (preg_match('/\s*\[((?:#?\d+)|#?Not in Corpus|https?:\/\/[^\]]+)\]\s*$/iu', $s, $m, PREG_OFFSET_CAPTURE)) {
        $marker = $m[1][0]; $off = $m[0][1];
        return [rtrim(substr($s, 0, $off)), $marker];
    }
    return [$s, null];
}
function corpusHref(?string $marker): ?string {
    if (!$marker) return null;
    $id = ltrim(trim($marker), '#');
    if (!ctype_digit($id)) return null;
    return 'https://dasg.ac.uk/corpus/textmeta.php?text=' . rawurlencode($id);
}
function dateHtml(string $date): string {
    // a1707, c1695, ?c1695 etc.: italicise the prefix letter as in target HTML.
    if (preg_match('/^([?]?)([ac])(.+)$/u', $date, $m)) return esc($m[1]).'<i>'.esc($m[2]).'</i>'.esc($m[3]);
    return esc($date);
}
function runHtml(Run $r, string $class = '', bool $markHighlight = false): string {
    $t = esc($r->text);
    if ($markHighlight && $r->highlight) $t = '<mark>'.$t.'</mark>';
    $classes = trim($class.($r->smallCaps ? ' small-caps' : ''));
    // Keep quote italics inside the classed span so its font-style cannot reset them.
    $quoteItalic = $r->italic && $class === 'quote';
    if ($quoteItalic) $t = '<i>'.$t.'</i>';
    $s = $classes !== '' ? '<span class="'.esc($classes).'">'.$t.'</span>' : $t;
    if ($r->italic && !$quoteItalic) $s = '<i>'.$s.'</i>';
    if ($r->bold) $s = '<strong>'.$s.'</strong>';
    if ($r->href) $s = '<a href="'.esc($r->href).'">'.$s.'</a>';
    return $s;
}

/** Remove a trailing corpus/URL marker even when Word has split it across several runs. */
function removeMarkerFromRuns(array $runs): array {
    $copy = array_map(fn($r) => clone $r, $runs);
    $full = implode('', array_map(fn($r) => $r->text, $copy));
    // Numeric corpus markers may occur before or after the page locator,
    // within the quotation, or split across Word runs.
    $pattern = '/\s*\[#\d+\]\s*|\s*\[#?\d+\]\s*$|\[#?\d+\]|\[https?:\/\/[^\]]+\]/u';
    if (preg_match($pattern, $full)) {
        $full = preg_replace($pattern, ' ', $full);
        // Preserve original run styling by removing matched byte ranges
        // from the concatenated stream and mapping survivors to their runs.
        $original = implode('', array_map(fn($r) => $r->text, $copy));
        preg_match_all($pattern, $original, $matches, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($matches[0]) as [$match, $offset]) {
            $end = $offset + strlen($match);
            $pos = 0;
            foreach ($copy as $r) {
                $len = strlen($r->text);
                $a = max(0, $offset - $pos);
                $b = min($len, $end - $pos);
                if ($b > $a) $r->text = substr($r->text, 0, $a).substr($r->text, $b);
                $pos += $len;
            }
        }
        return array_values(array_filter($copy, fn($r) => $r->text !== ''));
    }
    // Preserve legacy handling for terminal URLs and non-corpus markers.
    if (!preg_match('/\s*\[((?:#?\d+)|#?Not in Corpus|https?:\/\/[^\]]+)\]\s*$/iu', $full, $m, PREG_OFFSET_CAPTURE)) return $copy;
    $cut = $m[0][1]; $pos = 0;
    foreach ($copy as $r) {
        $len = strlen($r->text);
        if ($pos >= $cut) $r->text = '';
        elseif ($pos + $len > $cut) $r->text = rtrim(substr($r->text, 0, $cut - $pos));
        $pos += $len;
    }
    return array_values(array_filter($copy, fn($r) => $r->text !== ''));
}

function splitCitationRuns(array $runs): array {
    // Date is normally the leading bold run(s), sometimes with italic a/c prefix.
    $date = ''; $i = 0;
    while ($i < count($runs)) {
        $r = $runs[$i];
        if ($r->bold || trim($r->text)==='' || preg_match('/^[?ac0-9.\-]+$/u', trim($r->text))) {
            $date .= $r->text; $i++;
            if (preg_match('/\d/u', $date) && ($i>=count($runs) || !$runs[$i]->bold)) break;
        } else break;
    }
    $date = trim($date);
    return [$date, array_slice($runs, $i)];
}

function corpusId(?string $marker): ?string {
    if (!$marker) return null;
    $id = ltrim(trim($marker), '#');
    return ctype_digit($id) ? $id : null;
}

function getCorpusText(PDO $dbh, string $id): ?array {
    static $cache = [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    $stmt = $dbh->prepare('SELECT short_title, reference_editor AS ed, reference_author AS au, reference_volume AS vol FROM corpus_text WHERE reference_number = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $cache[$id] = ($row ?: null);
}

function renderDbReference(PDO $dbh, string $id, string $page, string $issue = '', string $volume = ''): string {
    $text = getCorpusText($dbh, $id);
    if (!$text) throw new RuntimeException("Corpus text {$id} not found in corpus_text");
    $title = (string)($text['short_title'] ?? '');
    $vol = trim((string)($text['vol'] ?? ''));
    if ($volume !== '' && !preg_match('/^'.preg_quote($volume, '/').'(?:\s|$)/u', $vol)) $vol = $volume;
    $pre = '';
    if (!empty($text['au'])) {
        $pre = '<span class="reference small-caps">'.esc(ucfirst(strtolower((string)$text['au']))).'</span> ';
    } elseif (!empty($text['ed'])) {
        $pre = '<span class="reference">'.esc((string)$text['ed']).'</span> ';
    }
    $inside = $pre.'<i><span class="reference">'.esc($title).'</span></i>';
    if ($vol !== '') $inside .= '<span class="reference"> '.esc($vol).'</span>';
    if ($issue !== '') $inside .= '<span class="reference"> '.esc($issue).'</span>';
    $href = 'https://dasg.ac.uk/corpus/textmeta.php?text='.rawurlencode($id);
    if ($issue !== '') $href .= '&issue='.rawurlencode($issue);
    $html = '<a target="_blank" rel="noopener noreferrer" href="'.esc($href).'" title="'.esc($title).'">'.$inside.'</a>';
    if ($page !== '') $html .= '<span class="reference"> </span><span class="reference pageref">'.esc($page).'</span>';
    return $html;
}

/** Shared syntax for citation issue labels and locators. */
function citationIssuePattern(): string {
    return 'No\.\s*\d+\.?';
}
function citationLocatorPattern(): string {
    return '(?:\[no page number\]|\d+(?:\s*:\s*\d+|[A-Za-z]|\s*[.-]\s*\d+)?)';
}

/** Split Word reference runs into a page value and optional issue. Database supplies title/author/volume. */
function referenceDetails(array $runs): array {
    $plain = norm(implode('', array_map(fn($r) => $r->text, $runs)));

    // Parse a numbered issue before the generic locator: otherwise "24. 185"
    // is mistaken for a compound page reference and the issue label is lost.
    $page = '';
    $issue = '';
    $locator = citationLocatorPattern();
    if (preg_match('/(?:^|\s)('.citationIssuePattern().')(?:\s+('.$locator.')\.?)?\s*$/ui', $plain, $m)) {
        $issue = $m[1];
        $page = $m[2] ?? '';
    } elseif (preg_match('/(?:^|\s)('.$locator.')\.?\s*$/u', $plain, $m)) {
        $page = $m[1];
    }

    return [$page, $issue];
}

/** Split styled Word runs at a byte offset in their concatenated UTF-8 text. */
function splitRunsAtOffset(array $runs, int $offset): array {
    $left=[]; $right=[]; $pos=0;
    foreach ($runs as $r) {
        $len = strlen($r->text);
        if ($pos + $len <= $offset) {
            $left[] = clone $r;
        } elseif ($pos >= $offset) {
            $right[] = clone $r;
        } else {
            $cut = $offset - $pos;
            $a = clone $r; $b = clone $r;
            $a->text = substr($r->text, 0, $cut);
            $b->text = substr($r->text, $cut);
            if ($a->text !== '') $left[] = $a;
            if ($b->text !== '') $right[] = $b;
        }
        $pos += $len;
    }
    // The separator belongs to neither semantic field.
    while ($left && trim(end($left)->text) === '') array_pop($left);
    while ($right && trim($right[0]->text) === '') array_shift($right);
    if ($left) $left[count($left)-1]->text = rtrim($left[count($left)-1]->text);
    if ($right) $right[0]->text = ltrim($right[0]->text);
    return [$left,$right];
}

function citationText(array $runs): string {
    return implode('', array_map(fn($r) => $r->text, $runs));
}

/** Parse the locator from the start of the post-title text, never from quotation words. */
function partitionCitation(array $runs, bool $forms): array {
    if (!$forms) return [$runs, [], true];
    $highlight = null; $pos = 0; $titleEnd = null; $titleClosed = false;
    foreach ($runs as $r) {
        if ($r->highlight) { $highlight = $pos; break; }
        if ($titleEnd !== null && !$r->italic && trim($r->text) !== '') $titleClosed = true;
        $pos += strlen($r->text);
        if (!$titleClosed && $r->italic && trim($r->text) !== '') {
            // Word often includes the separator space in the italic title run.
            // Leave it in the post-title tail for the locator pattern.
            $titleEnd = $pos - (strlen($r->text) - strlen(rtrim($r->text)));
        }
    }
    $full = citationText($runs);
    $limit = $highlight ?? strlen($full);
    if ($titleEnd !== null) {
        $tail = substr($full, $titleEnd, $limit - $titleEnd);
        // Publication year, Roman volume, issue, biblical book and locator.
        $prefix = '(?:\s+\(\d{4}\))?(?:\s+[IVXLCDM]+(?=\s|$))?(?:\s+'.citationIssuePattern().')?';
        $locator = citationLocatorPattern();
        $bible = preg_match('/Leabhraich(?:e|ean) an t-Seann Tiomnaidh|Tiomnadh Nuadh/iu', substr($full, 0, $titleEnd));
        $book = $bible ? '(?:\s+(?:[1-3]\s+)?[\p{L}]+\.?)?' : '';
        if (preg_match('/^'.$prefix.$book.'\s+'.$locator.'\.?(?=\s|$)/iu', $tail, $m)) {
            $boundary = $titleEnd + strlen($m[0]);
            return [...splitRunsAtOffset($runs, $boundary), true];
        }
        // A formatted title followed by a publication year can have no page.
        if (preg_match('/^'.$prefix.'/u', $tail, $m) && $highlight !== null) {
            $boundary = $titleEnd + strlen($m[0]);
            // Keep the original bibliography when no locator can be established.
            return [...splitRunsAtOffset($runs, $boundary), preg_match('/\(\d{4}\)/', $m[0]) === 1 || trim($tail) === trim($m[0])];
        }
    }
    // Without reliable title formatting, retain the original text rather than
    // replacing an uncertain reference with database metadata.
    return [...splitRunsAtOffset($runs, $limit), false];
}

function citationBodyHtml(PDO $dbh, array $runs, ?string $marker, string $quoteClass, bool $forms, array &$warnings): string {
    $id = corpusId($marker);
    $externalHref = ($marker && preg_match('/^https?:\/\//i', $marker)) ? $marker : null;

    [$refRuns, $quoteRuns, $confident] = partitionCitation($runs, $forms);
    [$page,$issue] = referenceDetails($refRuns);
    $refText = citationText($refRuns);
    if (($issue === '' && preg_match('/\bNo\./iu', $refText))
        || ($page === '' && preg_match('/(?:^|\s)\d[\d\s:.,;-]*$/u', trim($refText)))) {
        $warnings[] = 'Unparsed citation locator or issue; preserving Word reference: '.$refText;
        $id = null;
    }
    if (!$confident) {
        $warnings[] = 'Uncertain Forms citation boundary; preserving Word text: '.citationText($runs);
        $id = null;
    }
    $refHtml = '';
    if ($id !== null && !preg_match('/Leabhraich(?:e|ean) an t-Seann Tiomnaidh|Tiomnadh Nuadh|\(\d{4}\)/iu', citationText($refRuns))) {
        $volume = '';
        if (preg_match('/\s([IVXLCDM]+)(?=\s|$)/u', citationText($refRuns), $vm)) $volume = $vm[1];
        try { $refHtml = renderDbReference($dbh, $id, $page, $issue, $volume); }
        catch (RuntimeException $e) { $warnings[] = $e->getMessage(); }
    }
    if ($refHtml === '') {
        // Not in corpus / explicit URL / DB miss: preserve the Word reference formatting as fallback.
        if ($externalHref) {
            // For explicit DASG Fieldwork Archive links in both Forms and Senses,
            // link only the source name, leaving the following location as plain text.
            $refText = implode('', array_map(fn($r) => $r->text, $refRuns));
            $needle = 'DASG Fieldwork Archive';
            $pos = mb_stripos($refText, $needle, 0, 'UTF-8');
            if ($pos !== false) {
                // splitRunsAtOffset uses byte offsets, so derive byte positions from UTF-8 substrings.
                $beforeText = mb_substr($refText, 0, $pos, 'UTF-8');
                $matchText = mb_substr($refText, $pos, mb_strlen($needle, 'UTF-8'), 'UTF-8');
                $startByte = strlen($beforeText);
                $endByte = $startByte + strlen($matchText);
                [$beforeRuns, $fromMatch] = splitRunsAtOffset($refRuns, $startByte);
                [$matchRuns, $afterRuns] = splitRunsAtOffset($fromMatch, $endByte - $startByte);
                $beforeHtml=''; foreach ($beforeRuns as $r) $beforeHtml .= runHtml($r, 'reference');
                $matchHtml=''; foreach ($matchRuns as $r) $matchHtml .= runHtml($r, 'reference');
                // The location follows the linked archive name as plain text.
                // Normalise the boundary so there is exactly one visible space.
                if ($afterRuns) {
                    $afterRuns[0]->text = ltrim($afterRuns[0]->text);
                }
                // The text after the archive name is the citation locator/location,
                // matching the established Forms structure used by corpus citations.
                $afterText = trim(implode('', array_map(fn($r) => $r->text, $afterRuns)));
                $refHtml = $beforeHtml
                    . '<a target="_blank" rel="noopener noreferrer" href="'.esc($externalHref).'" title="DASG Fieldwork Archive">'.$matchHtml.'</a>'
                    . ($afterText !== ''
                        ? '<span class="reference"> </span><span class="reference pageref">'.esc($afterText).'</span>'
                        : '');
            } else {
                foreach ($refRuns as $r) $refHtml .= runHtml($r, 'reference');
                if ($refHtml !== '') $refHtml = '<a target="_blank" rel="noopener noreferrer" href="'.esc($externalHref).'">'.$refHtml.'</a>';
            }
        } else {
            // For non-database references (for example Dwelly), preserve the
            // styled bibliographic text but split a terminal page locator into
            // the same `reference pageref` structure used by database citations.
            $plainRef = implode('', array_map(fn($r) => $r->text, $refRuns));
            if ($page !== '' && preg_match('/(?:^|\s)'.preg_quote($page, '/').'\.?\s*$/u', $plainRef, $pm, PREG_OFFSET_CAPTURE)) {
                $pageByte = $pm[0][1] + (strlen($pm[0][0]) - strlen(ltrim($pm[0][0])));
                [$bibRuns, $pageRuns] = splitRunsAtOffset($refRuns, $pageByte);
                foreach ($bibRuns as $r) $refHtml .= runHtml($r, 'reference');
                if (corpusId($marker) !== null && $refHtml !== '') $refHtml = '<a target="_blank" rel="noopener noreferrer" href="'.esc(corpusHref($marker)).'">'.$refHtml.'</a>';
                $refHtml = rtrim($refHtml);
                if ($refHtml !== '') $refHtml .= '<span class="reference"> </span>';
                $refHtml .= '<span class="reference pageref">'.esc($page).'</span>';
            } else {
                foreach ($refRuns as $r) $refHtml .= runHtml($r, 'reference');
                if (corpusId($marker) !== null && $refHtml !== '') $refHtml = '<a target="_blank" rel="noopener noreferrer" href="'.esc(corpusHref($marker)).'">'.$refHtml.'</a>';
            }
        }
    }

    if ($forms && !str_contains($refHtml, 'class="reference pageref"')) {
        $refHtml .= '<span class="reference"> </span><span class="reference pageref">&nbsp;</span>';
    }
    $q=''; foreach ($quoteRuns as $r) $q .= runHtml($r, $quoteClass, $forms);
    // Match the established Forms HTML: the separator between the completed
    // reference/pageref and quotation is a literal space, not another reference span.
    return $refHtml . ($refHtml && $q ? ' ' : '') . $q;
}

function isCitationStart(string $t): bool {
    return (bool)preg_match('/^\??[ac]?(?:\d{2}\.\.|\d{2,4}-\d{2,4}|\d{3,4})(?=\s|$)/u', $t);
}
function senseLabel(string $t): ?array {
    if (preg_match('/^((?:[A-Z](?:\.\d+)*(?:\.[a-z])?|[IVX]+(?:\.\d+)?(?:\.[a-z])?|\d+(?:\.[a-z])?))\.\s*(.*)$/us', $t, $m)) return [$m[1], $m[2]];
    return null;
}
function senseId(string $label): string { return preg_replace('/[^A-Za-z0-9]/', '', $label); }
function labelDepth(string $label): int { return substr_count($label,'.')+1; }

function richRuns(array $runs, string $class='definition'): string {
    $out=''; foreach ($runs as $r) $out .= runHtml($r,$class,false); return $out;
}

/**
 * Render a sense definition while restoring word boundaries lost when Word
 * splits adjacent words into differently-formatted runs.  We only insert a
 * space when the source has no whitespace and both sides look like word text;
 * punctuation therefore remains attached to the preceding word.
 */
function senseDefinitionHtml(array $runs): string {
    // Word already records the intended spaces explicitly (usually in
    // w:t elements with xml:space="preserve").  Do not infer spaces at run
    // boundaries: Word may split a single word across runs (e.g. "carcas" +
    // "s" or "T" + "he") for editing-history reasons.
    //
    // Cross-references introduced by "See also" are special: each referenced
    // word form is lower-cased and rendered in small caps, while the following
    // part of speech remains italic.  The word form + POS form one link whose
    // title contains the lower-cased word form plus its part of speech. Word often fragments a small-caps
    // word across several runs, so collect adjacent small-caps runs first.
    $full = implode('', array_map(fn($r) => $r->text, $runs));
    if (stripos($full, 'See also') === false) return richRuns($runs, 'definition');

    $out=''; $i=0; $seenSeeAlso=false;
    while($i<count($runs)){
        $r=$runs[$i];
        if(!$seenSeeAlso){
            $out.=runHtml($r,'definition',false);
            if(stripos($r->text,'See also')!==false) $seenSeeAlso=true;
            $i++; continue;
        }

        if($r->smallCaps){
            $word='';
            while($i<count($runs) && $runs[$i]->smallCaps){
                $word.=$runs[$i]->text; $i++;
            }
            $word=mb_strtolower($word,'UTF-8');

            $space='';
            while($i<count($runs) && trim($runs[$i]->text)==='' && !$runs[$i]->italic){
                $space.=$runs[$i]->text; $i++;
            }

            if($i<count($runs) && $runs[$i]->italic){
                $pos='';
                while($i<count($runs) && $runs[$i]->italic){
                    $pos.=$runs[$i]->text; $i++;
                }
                $title=trim($word.' '.trim($pos));
                $out.='<a href="#" title="'.esc($title).'">';
                $out.='<span class="definition small-caps">'.esc($word).'</span>'.esc($space);
                $out.='<i><span class="definition">'.esc($pos).'</span></i></a>';
                continue;
            }

            // If a small-caps run after "See also" is not followed by an
            // italic POS, preserve it safely rather than manufacturing a link.
            $out.='<span class="definition small-caps">'.esc($word).'</span>'.esc($space);
            continue;
        }

        $out.=runHtml($r,'definition',false); $i++;
    }
    return $out;
}
function paraAfterLabel(Para $p, string $label): array {
    $need = strlen($label)+1; // label plus final dot
    $runs=[]; $left=$need;
    foreach ($p->runs as $r) {
        $c=clone $r;
        if ($left>0) {
            $len=strlen($c->text);
            if ($len <= $left) { $left-=$len; continue; }
            $c->text=substr($c->text,$left); $left=0;
        }
        // Strip only the leading whitespace immediately after the sense
        // label.  Do not strip leading whitespace from every subsequent run:
        // those spaces are significant and are explicitly stored by Word.
        if (empty($runs)) {
            $c->text=preg_replace('/^\s+/u','',$c->text,1) ?? $c->text;
        }
        if ($c->text!=='') $runs[]=$c;
    }
    return $runs;
}

function verbHeading(Para $para): ?array {
    $text = mb_strtolower(rtrim(norm($para->text()), ':'), 'UTF-8');
    $text = preg_replace('/\s*\/\s*/u', ' / ', $text);
    $text = preg_replace('/\b([12])\s+(sg|pl)\b/u', '$1$2', $text);
    $levels = [
        1 => ['present / future', 'past habitual / conditional', 'past', 'imperative', 'verbal noun', 'verbal adjective'],
        2 => ['active', 'passive / impersonal'],
        3 => ['1sg', '2sg', '1pl', '2pl', 'non-personal'],
        4 => ['independent', 'dependent', 'relative', 'independent / relative'],
    ];
    foreach ($levels as $level => $names) {
        if (!in_array($text, $names, true)) continue;
        foreach ($para->runs as $run) {
            if (trim($run->text) === '') continue;
            if ($level === 4 ? !$run->italic : !$run->bold) return null;
        }
        return [$level, $text];
    }
    return null;
}

function publicParagraphs(array $paras, array &$warnings): array {
    $result = []; $depth = 0;
    foreach ($paras as $para) {
        $text = citationText($para->runs);
        if ($depth && (isCitationStart(trim($text)) || in_array(trim($text), ['Forms', 'Senses'], true))) {
            $warnings[] = 'Unclosed editorial comment ended before: '.trim($text);
            $depth = 0;
        }
        $offset = 0; $kept = [];
        while ($offset < strlen($text)) {
            if (!$depth) {
                if (!preg_match('/\[DM\s*:/iu', $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
                    $kept[] = [$offset, strlen($text)]; break;
                }
                $start = $match[0][1];
                $kept[] = [$offset, $start];
                $warnings[] = 'Omitted editorial discussion: '.trim(substr($text, $start));
                $offset = $start + strlen($match[0][0]); $depth = 1;
            }
            while ($offset < strlen($text) && $depth) {
                if ($text[$offset] === '[') $depth++;
                if ($text[$offset] === ']') $depth--;
                $offset++;
            }
        }
        $runs = []; $pos = 0;
        foreach ($para->runs as $run) {
            foreach ($kept as [$start, $end]) {
                $from = max($start, $pos); $to = min($end, $pos + strlen($run->text));
                if ($to > $from) { $copy = clone $run; $copy->text = substr($run->text, $from - $pos, $to - $from); $runs[] = $copy; }
            }
            $pos += strlen($run->text);
        }
        $clean = new Para($runs);
        if (preg_match('/\[(?!https?\b)[A-Z]{2,}\s*:|\?\?|\ba typo\b|Some examples may belong/iu', $clean->text())) {
            $warnings[] = 'Possible editorial material or unresolved cross-reference retained: '.$clean->text();
        }
        if (!$clean->isBlank()) $result[] = $clean;
    }
    if ($depth) $warnings[] = 'Unclosed editorial comment at end of document';
    return $result;
}

function buildForms(PDO $dbh, array $paras, array &$warnings): string {
    $start=null;$end=null;
    foreach($paras as $i=>$p){ if(strcasecmp($p->text(),'Forms')===0)$start=$i+1; if(strcasecmp($p->text(),'Senses')===0){$end=$i;break;} }
    if($start===null||$end===null)return '';
    $html=''; $openSections=0; $ulOpen=false; $seenStructuralHeading=false;
    $verb = false; $levels = [];
    for ($n=$start; $n<$end; $n++) if (verbHeading($paras[$n]) !== null) { $verb=true; break; }
    for($i=$start;$i<$end;$i++){
        $p=$paras[$i];$t=$p->text(); if($t==='')continue;
        if(isCitationStart($t)){
            if(!$ulOpen){$html.='<ul class="forms-citations">';$ulOpen=true;}
            [$raw,$marker]=stripMarker($t);

            // Word may put a citation marker (including an explicit [https://...] URL)
            // in its own paragraph immediately after the Forms citation. Consume it
            // here so it anchors the bibliographic reference instead of becoming a
            // new structural Forms heading.
            if($marker===null){
                $next=$i+1;
                while($next<$end && $paras[$next]->isBlank()) $next++;
                if($next<$end){
                    [$markerText,$standaloneMarker]=stripMarker($paras[$next]->text());
                    if($standaloneMarker!==null && trim($markerText)===''){
                        $marker=$standaloneMarker;
                        $i=$next;
                    }
                }
            }

            $runs=removeMarkerFromRuns($p->runs); [$date,$rest]=splitCitationRuns($runs);
            $html.='<li><div class="date">'.dateHtml($date).'</div><div class="citation">'.citationBodyHtml($dbh,$rest,$marker,'quote',true,$warnings).'</div></li>';
            continue;
        }
        if($ulOpen){$html.='</ul>';$ulOpen=false;}
        if ($verb) {
            $heading = verbHeading($p);
            if ($heading !== null) {
                [$level, $name] = $heading;
                while ($levels && end($levels) >= $level) { $html .= '</section>'; array_pop($levels); }
                $tag = 'h'.($level + 2);
                $html .= '<section class="verb-form verb-form-level-'.$level.'"><'.$tag.'>'.esc($name).'</'.$tag.'>';
                $levels[] = $level;
            } else {
                $warnings[] = 'Unclassified verb Forms paragraph retained: '.$t;
                $html .= '<p>'.richRuns($p->runs, '').'</p>';
            }
            continue;
        }
        $low=mb_strtolower(rtrim($t,':'),'UTF-8');
        if(in_array($low,['singular','plural'],true)){
            $seenStructuralHeading=true;
            // close case section, and number section when moving to a new top-level number heading
            if($openSections>0){$html.=str_repeat('</section>', $openSections);$openSections=0;}
            $html.='<section><h3>'.esc(mb_strtolower(rtrim($t, ':'), 'UTF-8')).'</h3>'; $openSections=1;
        } elseif(preg_match('/^(nominative|genitive|dative|vocative)$/u',$low)){
            $seenStructuralHeading=true;
            if($openSections>1){$html.='</section>';$openSections=1;}
            $html.='<section><h4>'.esc($low).'</h4>'; $openSections=2;
        } else {
            // Introductory prose before the first Forms heading is prose, not a heading.
            if(!$seenStructuralHeading){
                $html.='<p>'.richRuns($p->runs,'').'</p>';
                continue;
            }
            // A grammatical grouping such as "Attributive following nm", Predicative, Adverbial.
            if($openSections>0){$html.=str_repeat('</section>', $openSections);$openSections=0;}
            $html.='<section><h3>'.esc(mb_strtolower(rtrim($t, ':'), 'UTF-8')).'</h3>'; $openSections=1;
        }
    }
    if($ulOpen)$html.='</ul>'; if($openSections)$html.=str_repeat('</section>',$openSections);
    return $html.str_repeat('</section>', count($levels));
}

function buildSenseCitation(PDO $dbh, Para $meta, Para $quote, array &$warnings, ?string $markerOverride = null): string {
    [$qt,$marker]=stripMarker($quote->text());
    // The metadata line takes precedence if both lines contain a marker.
    $marker = anywhereCorpusMarker($meta->text()) ?? $markerOverride ?? $marker;
    [$date,$rest]=splitCitationRuns(removeMarkerFromRuns($meta->runs));
    $ref=citationBodyHtml($dbh,$rest,$marker,'reference',false,$warnings);
    // Quote formatting comes from quote paragraph; remove marker and render as quote.
    $qr=removeMarkerFromRuns($quote->runs); $qh=''; foreach($qr as $r)$qh.=runHtml($r,'quote');
    return '<li><div class="date">'.dateHtml($date).'</div><div class="citation">'.$ref.'<br>'.$qh.'</div></li>';
}

function buildSenses(PDO $dbh, array $paras, array &$warnings): string {
    $start=null; foreach($paras as $i=>$p)if(strcasecmp($p->text(),'Senses')===0){$start=$i+1;break;}
    if($start===null)return '';

    // Some entries have exactly one unnumbered sense. In that case the first
    // non-blank paragraph after "Senses" is the definition, followed by the
    // usual citation metadata/quotation pairs. Do not invent a "1." label.
    $nonBlank=[];
    for($n=$start;$n<count($paras);$n++) if(!$paras[$n]->isBlank()) $nonBlank[]=$n;
    $hasNumberedSense=false;
    foreach($nonBlank as $n) if(senseLabel($paras[$n]->text())) { $hasNumberedSense=true; break; }
    if(!$hasNumberedSense && $nonBlank){
        $defIndex=$nonBlank[0];
        // A single unnumbered sense still uses the normal collapsible sense
        // wrapper; only the visible sense number is omitted.
        $id='single';
        $html='<ul><li><p>'.senseDefinitionHtml($paras[$defIndex]->runs).'&nbsp;';
        $html.='<a class="fnag-toggle" href="#fnag-sense-'.$id.'" data-bs-toggle="collapse" role="button" aria-expanded="true" aria-controls="fnag-sense-'.$id.'"><span class="fas fa-sort">&nbsp;</span></a></p>';
        $html.='<div class="collapse show sense-list" id="fnag-sense-'.$id.'">';
        $citations='';
        $i=$defIndex+1;
        while($i<count($paras)){
            if($paras[$i]->isBlank()){ $i++; continue; }
            $t=$paras[$i]->text();
            if(isCitationStart($t)){
                $j=$i+1; while($j<count($paras)&&$paras[$j]->isBlank())$j++;
                if($j<count($paras) && !isCitationStart($paras[$j]->text()) && !senseLabel($paras[$j]->text())){
                    // Word may place a trailing corpus/URL marker in its own paragraph.
                    // Treat that paragraph as belonging to this citation rather than as sense prose.
                    $markerOverride=null; $next=$j+1;
                    while($next<count($paras)&&$paras[$next]->isBlank())$next++;
                    if($next<count($paras)){
                        [$markerText,$standaloneMarker]=stripMarker($paras[$next]->text());
                        if($standaloneMarker!==null && trim($markerText)===''){
                            $markerOverride=$standaloneMarker;
                        }
                    }
                    $citations.=buildSenseCitation($dbh,$paras[$i],$paras[$j],$warnings,$markerOverride);
                    $i=$markerOverride!==null ? $next+1 : $j+1; continue;
                }
                $warnings[]="Sense citation metadata without following quote: $t";
                $i++; continue;
            }
            $warnings[]="Unclassified single-sense paragraph: $t";
            $i++;
        }
        if($citations!=='') $html.='<ul>'.$citations.'</ul>';
        $html.='</div></li></ul>';
        return $html;
    }

    $html='<ul>'; $i=$start; $senseOpen=false; $citOpen=false; $currentId=null;
    while($i<count($paras)){
        $p=$paras[$i];$t=$p->text(); if($t===''){ $i++; continue; }
        $lab=senseLabel($t);
        if($lab){
            if($citOpen){$html.='</ul>';$citOpen=false;}
            if($senseOpen){$html.='</div></li>';$senseOpen=false;}
            [$label,$def]=$lab; $id=senseId($label); $currentId=$id;
            $after=paraAfterLabel($p,$label); $depth=labelDepth($label);
            // A pure structural heading (e.g. II. With a modifier.) has no following citation.
            $j=$i+1; while($j<count($paras)&&$paras[$j]->isBlank())$j++;
            $next=$j<count($paras)?$paras[$j]->text():'';
            $hasCitation=isCitationStart($next);
            // Scan explanatory prose until the next sense label. A lettered
            // heading may have several definition/note paragraphs before its
            // first citation (e.g. manntach A.).
            if(!$hasCitation) {
                for($k=$j;$k<count($paras);$k++){
                    $candidate=$paras[$k]->text();
                    if($candidate==='' ) continue;
                    if(senseLabel($candidate)) break;
                    if(isCitationStart($candidate)) { $hasCitation=true; break; }
                }
            }
            if(!$hasCitation && $depth===1){
                $html.='<li><strong>'.esc($label).'.</strong> '.senseDefinitionHtml($after).'</li>'; $i++; continue;
            }
            $html.='<li><p><strong>'.esc($label).'.</strong> '.senseDefinitionHtml($after).'&nbsp;';
            $html.='<a class="fnag-toggle" href="#fnag-sense-'.$id.'" data-bs-toggle="collapse" role="button" aria-expanded="true" aria-controls="fnag-sense-'.$id.'"><span class="fas fa-sort">&nbsp;</span></a></p>';
            $html.='<div class="collapse show sense-list" id="fnag-sense-'.$id.'">'; $senseOpen=true;
            $i++; continue;
        }
        if($senseOpen && isCitationStart($t)){
            if(!$citOpen){$html.='<ul>'; $citOpen=true;}
            $j=$i+1; while($j<count($paras)&&$paras[$j]->isBlank())$j++;
            if($j<count($paras) && !senseLabel($paras[$j]->text()) && !isCitationStart($paras[$j]->text())){
                // Word may place a trailing corpus/URL marker in its own paragraph.
                $markerOverride=null; $next=$j+1;
                while($next<count($paras)&&$paras[$next]->isBlank())$next++;
                if($next<count($paras)){
                    [$markerText,$standaloneMarker]=stripMarker($paras[$next]->text());
                    if($standaloneMarker!==null && trim($markerText)===''){
                        $markerOverride=$standaloneMarker;
                    }
                }
                $html.=buildSenseCitation($dbh,$p,$paras[$j],$warnings,$markerOverride);
                $i=$markerOverride!==null ? $next+1 : $j+1; continue;
            }
            $warnings[]="Sense citation metadata without following quote: $t"; $i++; continue;
        }
        if($senseOpen){
            // Intermediate prose/subheading inside a sense (e.g. possessive/prepositional).
            if($citOpen){$html.='</ul>';$citOpen=false;}
            $html.='<p>'.richRuns($p->runs).'</p>'; $i++; continue;
        }
        $warnings[]="Unclassified Senses paragraph: $t"; $i++;
    }
    if($citOpen)$html.='</ul></div>'; else if($senseOpen)$html.='</div>';
    if($senseOpen)$html.='</li>'; $html.='</ul>';
    return $html;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
$warnings=[]; $paras=publicParagraphs(readDocx($input), $warnings);
$forms=buildForms($dbh,$paras,$warnings); $senses=buildSenses($dbh,$paras,$warnings);
file_put_contents($outDir.'/forms.html',$forms."\n");
file_put_contents($outDir.'/senses.html',$senses."\n");
file_put_contents($outDir.'/warnings.txt',implode("\n",$warnings).($warnings?"\n":""));
fwrite(STDOUT,"Wrote forms.html, senses.html and warnings.txt to $outDir\n");
}
