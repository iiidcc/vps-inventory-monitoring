<?php
declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

/** A deliberately narrow XLSX interchange format: one table, no formula engine,
 * no relationship traversal, no extraction to disk on import. */
final class Workbook
{
    public const COLUMNS = [
        'name','vendor_id','pid','sort','place','route','remark','vurl','buy','ceping','rule_json',
        'cpu','ram','disk','frame','ip4','ip6','flow','bandwidth','monthly','yearly','currency','price_extra',
        'enabled','visible','monitor','allow_sub','notify','hot','featured',
    ];
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const SHEET = 'xl/worksheets/sheet1.xml';
    private const STRINGS = 'xl/sharedStrings.xml';
    private const ROWS = 500;
    private const LIMIT = 4 * 1024 * 1024;
    private const EXPANDED = 12 * 1024 * 1024;

    private static function check(bool $pass, string $message = '不是受支持的单工作表 XLSX 文件。'): void
    {
        if (!$pass) throw new InvalidArgumentException($message);
    }

    private static function ready(): void
    {
        self::check(class_exists(ZipArchive::class) && class_exists(DOMDocument::class),
            '处理 Excel 需要 PHP 的 zip 和 dom 扩展。');
    }

    private static function letter(int $index): string
    {
        return ($index >= 26 ? chr(64 + intdiv($index, 26)) : '').chr(65 + ($index % 26));
    }

    private static function text(string $s): string
    {
        self::check(strlen($s) <= 32767 && preg_match('/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]*$/Du', $s) === 1,
            '单元格过长、编码错误或含有不支持的字符。');
        self::check(!preg_match('/^\s*=/u', $s), '请将公式先转换为纯文本值。');
        return $s;
    }

    /** @param array<array|object> $products */
    public static function export(array $products): string
    {
        self::ready();
        self::check(count($products) <= self::ROWS, '一次最多导出 500 条套餐。');
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $sheet = $xml.'<worksheet xmlns="'.self::NS.'"><sheetViews><sheetView workbookViewId="0">'
            .'<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<cols><col min="1" max="'.count(self::COLUMNS).'" width="20" customWidth="1"/></cols><sheetData>';
        $used = 0;
        for ($i=0,$rows=array_values($products); $i <= count($rows); ++$i) {
            $n = $i + 1;
            $sheet .= '<row r="'.$n.'">';
            $row = $i ? (array)$rows[$i-1] : [];
            foreach (self::COLUMNS as $j=>$key) {
                $value = $i ? ($row[$key] ?? '') : $key;
                self::check(is_scalar($value), '模板只支持单值文本或数字。');
                $value = self::text(is_bool($value) ? (string)(int)$value : (string)$value);
                $used += strlen($value);
                self::check($used <= self::LIMIT, '导出内容超过 4 MiB，请分批导出。');
                // Inline text only. Preserve leading zeroes, whitespace and CRLF.
                $value = str_replace("\r", '&#13;', htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
                $sheet .= '<c r="'.self::letter($j).$n.'" t="inlineStr"><is><t xml:space="preserve">'.$value.'</t></is></c>';
                self::check(strlen($sheet) <= self::LIMIT - 150, '工作表较大，请分批导出。');
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData><autoFilter ref="A1:'.self::letter(count(self::COLUMNS)-1).$n.'"/></worksheet>';
        $parts = [
            '[Content_Types].xml' => $xml.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/'.self::SHEET.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => $xml.'<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $xml.'<workbook xmlns="'.self::NS.'" xmlns:r="'.self::REL.'"><sheets><sheet name="套餐" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $xml.'<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'.self::REL.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            self::SHEET => $sheet,
        ];
        $path = @tempnam(sys_get_temp_dir(), 'vps-sheet-');
        self::check(is_string($path), '无法创建临时文件。');
        $zip = new ZipArchive();
        $open = false;
        try {
            self::check(@$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, '无法创建 Excel 工作簿。');
            $open = true;
            foreach ($parts as $file=>$content) self::check($zip->addFromString($file,$content), '无法写入工作簿。');
            $ok = @$zip->close();
            $open = false;
            self::check($ok, '无法写入工作簿。');
            $data = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
            self::check(is_string($data) && $data !== '' && strlen($data) <= self::LIMIT, '工作簿超过限制或写入失败。');
            return $data;
        } finally {
            if ($open) @$zip->close();
            if (is_file($path)) @unlink($path);
        }
    }

    /** @return array<int,array<string,string>> */
    public static function read(string $path): array
    {
        self::ready();
        self::check($path !== '' && !str_contains($path, "\0") && !str_contains($path, '://')
            && is_file($path) && is_readable($path), '未收到可读取的本地文件。');
        $size = filesize($path);
        self::check(is_int($size) && $size > 0 && $size <= self::LIMIT, '文件为空或超过 4 MiB。');
        $zip = new ZipArchive();
        self::check(@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, '不支持损坏或加密的工作簿。');
        try {
            self::check($zip->numFiles >= 3 && $zip->numFiles <= 96, '压缩包文件数量异常。');
            $seen = [];
            $total = 0;
            foreach (range(0,$zip->numFiles-1) as $i) {
                $entry = $zip->statIndex($i);
                self::check(is_array($entry));
                $key = strtolower($entry['name']);
                self::check(!isset($seen[$key]) && !str_contains($key, chr(92)) && !str_starts_with($key,'/')
                    && !preg_match('~(?:^|/)\.\.?(/|$)|\.bin$|^xl/(?:externallinks|macrosheets|embeddings)/~', $key));
                if (preg_match('~^xl/worksheets/[^/]+\.xml$~', $key)) self::check($key === self::SHEET,'请使用单工作表模板。');
                $bytes = $entry['size'];
                $packed = $entry['comp_size'];
                self::check($bytes >= 0 && $bytes <= self::LIMIT && $packed >= 0 && $packed <= $size
                    && $bytes <= max(65536, $packed * 300) && ($total += $bytes) <= self::EXPANDED
                    && ($entry['encryption_method'] ?? 0) === 0, '压缩内容异常、过大或已加密。');
                $seen[$key] = $entry;
            }
            self::check(isset($seen['[content_types].xml'], $seen['xl/workbook.xml'], $seen[self::SHEET]));
            $strings = isset($seen[strtolower(self::STRINGS)]) ? self::shared(self::part($zip,self::STRINGS,$seen[strtolower(self::STRINGS)])) : [];
            return self::rows(self::part($zip,self::SHEET,$seen[self::SHEET]), $strings);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable) {
            throw new InvalidArgumentException('无法读取工作簿，请检查模板和文件格式。');
        } finally {
            @$zip->close();
        }
    }

    private static function part(ZipArchive $zip, string $name, array $stat): string
    {
        self::check($stat['name'] === $name && $stat['size'] > 0);
        $stream = @$zip->getStream($name);
        self::check(is_resource($stream));
        try {
            $contents = stream_get_contents($stream, $stat['size'] + 1);
        } finally {
            fclose($stream);
        }
        self::check(is_string($contents) && strlen($contents) === $stat['size']
            && hash('crc32b',$contents) === sprintf('%08x', $stat['crc'] & 0xffffffff));
        return $contents;
    }

    private static function root(string $xml, string $name): DOMElement
    {
        // Refuse DTDs before parsing, including alternate encodings. Do not load
        // external resources, expand entities, apply XInclude or resolve links.
        self::check(!str_contains($xml,"\0") && preg_match('//u',$xml) === 1
            && substr_count($xml,'<') <= 125000 && substr_count($xml,'=') <= 130000
            && !preg_match('~<!\s*(?:DOCTYPE|ENTITY)\b|<\?xml-stylesheet~i',$xml)
            && !preg_match('~<\?xml\s+[^?]*encoding\s*=\s*["\'](?!utf-8["\'])~i',$xml),
            '不支持含外部资源声明、无效编码或过于复杂的工作表。');
        $doc = new DOMDocument();
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse = false;
        $old = libxml_use_internal_errors(true);
        try {
            $flags = LIBXML_NONET | LIBXML_COMPACT | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0);
            self::check($doc->loadXML($xml, $flags) && !$doc->doctype);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        $root = $doc->documentElement;
        self::check($root && $root->localName === $name && in_array($root->namespaceURI,
            [self::NS, 'http://purl.oclc.org/ooxml/spreadsheetml/main'], true));
        foreach (['f','formula','formula1','formula2'] as $tag) {
            self::check($doc->getElementsByTagNameNS('*',$tag)->length === 0,'不接受公式，请将公式转换为值。');
        }
        return $root;
    }

    private static function children(DOMElement $parent, string $tag): \Generator
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $tag && $child->namespaceURI === $parent->namespaceURI) {
                yield $child;
            }
        }
    }

    private static function stringValue(DOMElement $node): string
    {
        $value = '';
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->namespaceURI !== $node->namespaceURI) continue;
            if ($child->localName === 't') $value .= $child->textContent;
            if ($child->localName === 'r') {
                foreach (self::children($child, 't') as $piece) $value .= $piece->textContent;
            }
            self::check(strlen($value) <= 32767, '字符串过长。');
        }
        return self::text($value);
    }

    private static function shared(string $xml): array
    {
        $out = [];
        $root = self::root($xml,'sst');
        foreach (self::children($root,'si') as $entry) {
            self::check(count($out) < (self::ROWS+1) * count(self::COLUMNS), '共享字符串表过大。');
            $out[] = self::stringValue($entry);
        }
        return $out;
    }

    private static function cell(DOMElement $cell, array $strings): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            $inline = self::children($cell,'is')->current();
            return $inline ? self::stringValue($inline) : '';
        }
        self::check(in_array($type, ['','s','n','b','str'],true),'只支持文本、数字和布尔值。');
        $raw = self::children($cell,'v')->current()?->textContent ?? '';
        if ($raw === '') return '';
        if ($type === 's') {
            self::check(preg_match('/^[0-9]{1,6}$/D',$raw) === 1 && isset($strings[(int)$raw]), '无效的共享字符串索引。');
            return $strings[(int)$raw];
        }
        if ($type === 'b') self::check($raw === '0' || $raw === '1');
        if ($type === '' || $type === 'n') self::check(is_numeric($raw),'工作表包含不规范的数值，请将该列改为文本。');
        return self::text($raw);
    }

    private static function rows(string $xml, array $strings): array
    {
        $root = self::root($xml,'worksheet');
        $blocks = iterator_to_array(self::children($root,'sheetData'),false);
        self::check(count($blocks) === 1);
        $cols = [];
        foreach (array_keys(self::COLUMNS) as $i) $cols[self::letter($i)] = $i;
        $header = $rows = [];
        $previous = $total = 0;
        foreach (self::children($blocks[0],'row') as $row) {
            $line = $row->getAttribute('r');
            if ($line === '') $line = (string)($previous + 1);
            self::check(preg_match('/^[1-9][0-9]{0,2}$/D',$line) === 1 && (int)$line > $previous && (int)$line <= self::ROWS+1,
                '最多导入 500 条套餐，且行号必须连续递增。');
            $previous = (int)$line;
            $cells = [];
            $index = -1;
            foreach (self::children($row,'c') as $cell) {
                $coord = $cell->getAttribute('r');
                if ($coord === '') {
                    ++$index;
                } else {
                    self::check(preg_match('/^([A-Z]{1,2})([1-9][0-9]{0,2})$/D', $coord, $matches) === 1 &&
                        $matches[2] === $line && isset($cols[$matches[1]]) && $cols[$matches[1]] > $index, '单元格列号异常。');
                    $index = $cols[$matches[1]];
                }
                self::check($index < count(self::COLUMNS),'列数超过模板限制。');
                $value = self::cell($cell,$strings);
                $total += strlen($value);
                self::check($total <= self::LIMIT,'数据展开后超过 4 MiB。');
                if ($value !== '') $cells[$index] = $value;
            }
            if ($line === '1') {
                $header = array_map('trim', $cells);
                self::check(array_is_list($header) && count($header) === count(array_unique($header))
                    && !array_diff($header,self::COLUMNS) && !array_diff(['name','vendor_id','vurl','buy'],$header),
                    '第一行必须使用导出模板中的英文列名，至少包含 name、vendor_id、vurl、buy，且不能有空列或重复列。');
                continue;
            }
            self::check($header !== [] && !array_diff_key($cells,$header), '缺少表头或存在多余数据列。');
            if (!$cells) continue;
            $record = [];
            foreach ($header as $i=>$key) $record[$key] = $cells[$i] ?? '';
            $rows[] = $record;
        }
        self::check($rows !== [], '工作表没有可导入的套餐。');
        return $rows;
    }
}
