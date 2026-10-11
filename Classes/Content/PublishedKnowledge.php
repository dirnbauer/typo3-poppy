<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Content;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use Webconsulting\Poppy\Protocol\ProtocolError;

final readonly class PublishedKnowledge
{
    public function __construct(private ConnectionPool $pool, private SiteFinder $siteFinder) {}

    public function read(Site $site, array $source): array
    {
        // An administrator can explicitly select another configured site's public knowledge.
        // The request cannot supply a site identifier, slug or heading.
        if (!empty($source['site'])) {
            try {
                $site = $this->siteFinder->getSiteByIdentifier($source['site']);
            } catch (SiteNotFoundException) {
                throw new ProtocolError('not_found', 404);
            }
        }
        $pages = $this->pool->getConnectionForTable('pages');
        $candidates = $pages->select(['*'], 'pages', ['slug' => $source['slug'], 'sys_language_uid' => 0, 'deleted' => 0])->fetchAllAssociative();
        $matches = [];
        foreach ($candidates as $candidate) {
            $ancestor = $candidate;
            $seen = [];
            while (self::visible($ancestor) && (int)$ancestor['doktype'] === 1 && !isset($seen[$ancestor['uid']]) && count($seen) < 100) {
                if ((int)$ancestor['uid'] === $site->getRootPageId()) {
                    $matches[] = $candidate;
                    break;
                }
                // A nested site is a separate publication boundary.
                if (!empty($ancestor['is_siteroot'])) {
                    break;
                }
                $seen[$ancestor['uid']] = true;
                $ancestor = $pages->select(['*'], 'pages', ['uid' => (int)$ancestor['pid'], 'deleted' => 0])->fetchAssociative();
                if (!$ancestor) {
                    break;
                }
            }
        }
        if (count($matches) !== 1) {
            throw new ProtocolError('not_found', 404);
        }
        $page = $matches[0];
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
