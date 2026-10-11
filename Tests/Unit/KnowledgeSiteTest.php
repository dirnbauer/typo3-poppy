<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\EmptyRestrictionContainer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use Webconsulting\Poppy\Content\PublishedKnowledge;
use Webconsulting\Poppy\Protocol\ProtocolError;

final class KnowledgeSiteTest extends TestCase
{
    private Connection $db;
    private PublishedKnowledge $knowledge;
    private Site $issuer;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class]);
        $this->db->defaultRestrictionContainer = EmptyRestrictionContainer::class;
        $this->db->executeStatement('CREATE TABLE pages (uid INTEGER PRIMARY KEY, pid INTEGER, slug TEXT, title TEXT, doktype INTEGER DEFAULT 1, is_siteroot INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0, sys_language_uid INTEGER DEFAULT 0)');
        $this->db->executeStatement('CREATE TABLE tt_content (uid INTEGER PRIMARY KEY, pid INTEGER, CType TEXT, header TEXT, bodytext TEXT, hidden INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0, sys_language_uid INTEGER DEFAULT 0, sorting INTEGER DEFAULT 0)');
        foreach ([[505,0,'/','Lab',1], [1400,0,'/','Agent Nexus',1], [1402,1400,'/poppy','Poppy',0], [99,505,'/poppy','Other site',0]] as [$uid,$pid,$slug,$title,$root]) {
            $this->db->executeStatement('INSERT INTO pages (uid,pid,slug,title,is_siteroot) VALUES (?,?,?,?,?)',[$uid,$pid,$slug,$title,$root]);
        }
        $this->db->executeStatement("INSERT INTO tt_content (uid,pid,CType,header,bodytext) VALUES (1,1402,'text','What TYPO3 Lab says','<p>Published answer</p>')");
        $pool = $this->createStub(ConnectionPool::class);
        $pool->method('getConnectionForTable')->willReturn($this->db);
        $finder = $this->createStub(SiteFinder::class);
        $finder->method('getSiteByIdentifier')->willReturn(new Site('agent-nexus',1400,['base'=>'https://lab.example/agent-nexus/']));
        $this->issuer = new Site('desiderio',505,['base'=>'https://lab.example/']);
        $this->knowledge = new PublishedKnowledge($pool,$finder);
    }

    public function testExplicitSiteReturnsItsOwnPublishedTextAndCanonicalSource(): void
    {
        $answer = $this->knowledge->read($this->issuer,['site'=>'agent-nexus','slug'=>'/poppy','header'=>'What TYPO3 Lab says']);
        self::assertSame('Published answer',$answer['answer']);
        self::assertSame('https://lab.example/agent-nexus/poppy/',$answer['source']);
    }

    public function testDefaultSourceCannotReadAnotherSite(): void
    {
        $this->expectException(ProtocolError::class);
        $this->knowledge->read($this->issuer,['slug'=>'/poppy','header'=>'What TYPO3 Lab says']);
    }

    public function testHiddenSourceSiteDoesNotExposeItsDescendants(): void
    {
        $this->db->executeStatement('UPDATE pages SET hidden=1 WHERE uid=1400');
        $this->expectException(ProtocolError::class);
        $this->knowledge->read($this->issuer,['site'=>'agent-nexus','slug'=>'/poppy','header'=>'What TYPO3 Lab says']);
    }

    public function testAmbiguousPagesInsideTheSelectedSiteAreRejected(): void
    {
        $this->db->executeStatement("INSERT INTO pages (uid,pid,slug,title) VALUES (1403,1400,'/poppy','Duplicate')");
        $this->expectException(ProtocolError::class);
        $this->knowledge->read($this->issuer,['site'=>'agent-nexus','slug'=>'/poppy','header'=>'What TYPO3 Lab says']);
    }
}
