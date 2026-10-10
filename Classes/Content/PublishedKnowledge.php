<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Content;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use Webconsulting\Poppy\Protocol\ProtocolError;

final readonly class PublishedKnowledge
{
    public function __construct(private ConnectionPool $pool) {}

    public function read(Site $site, array $source): array
    {
        $pages = $this->pool->getConnectionForTable('pages');
        $page = $pages->select(['*'], 'pages', ['slug' => $source['slug'], 'sys_language_uid' => 0, 'deleted' => 0])->fetchAssociative();
        if (!$page) {
            throw new ProtocolError('not_found', 404);
        }
        $ancestor = $page;
        $seen = [];
        while (true) {
            if (!self::visible($ancestor) || isset($seen[$ancestor['uid']]) || (int)$ancestor['doktype'] !== 1) {
                throw new ProtocolError('not_found', 404);
            }
            $seen[$ancestor['uid']] = true;
            if ((int)$ancestor['uid'] === $site->getRootPageId()) {
                break;
            }
            $ancestor = $pages->select(['*'], 'pages', ['uid' => (int)$ancestor['pid'], 'deleted' => 0])->fetchAssociative();
            if (!$ancestor || count($seen) > 100) {
                throw new ProtocolError('not_found', 404);
            }
        }
        // Explicitly selected public text records only; never render plugins or read arbitrary tables.
        $rows = $this->pool->getConnectionForTable('tt_content')->select(
            ['*'], 'tt_content', ['pid' => (int)$page['uid'], 'CType' => 'text',
                'header' => $source['header'], 'sys_language_uid' => 0, 'deleted' => 0], [], ['sorting' => 'ASC'],
        )->fetchAllAssociative();
        $text = [];
        foreach ($rows as $row) {
            if (self::visible($row)) {
                $text[] = self::plainText($row['bodytext']);
            }
        }
        if ($text === []) {
            throw new ProtocolError('not_found', 404);
        }
        return ['title' => $page['title'], 'answer' => implode("\n\n", $text),
            'source' => rtrim((string)$site->getBase(), '/') . '/' . ltrim($page['slug'], '/') . '/',
            'language' => 'en', 'signed_in' => false];
    }

    public static function visible(array $row): bool
    {
        return empty($row['hidden']) && empty($row['deleted']) && empty($row['t3ver_wsid'])
            && empty($row['fe_group']) && empty($row['tx_x402_paywall_enabled'])
            && (empty($row['starttime']) || (int)$row['starttime'] <= time())
            && (empty($row['endtime']) || (int)$row['endtime'] > time());
    }

    public static function plainText(string $html): string
    {
        $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', '', $html) ?? '';
        $html = preg_replace('~</(?:p|li|h[1-6])>|<br\s*/?>~i', "\n", $html) ?? '';
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
