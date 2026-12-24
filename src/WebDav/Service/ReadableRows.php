<?php

namespace YesWiki\WebDav\Service;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\DbService;

/** The current rows of `pages` that the signed-in person may read. */
class ReadableRows
{
    public function __construct(private readonly DbService $db, private readonly PageManager $pages, private readonly AclService $acls)
    {
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<array<string, mixed>> the rows of that type, their body decoded
     */
    public function ofType(string $type, string $where = '', array $params = []): array
    {
        $sql = "SELECT * FROM {$this->db->prefixTable('pages')} WHERE latest = 'Y' AND {$this->db->quoteIdentifier('type')} = ?{$where}";
        $params = [$type, ...$params];
        $readable = $this->acls->updateRequestWithACL();
        if (!$this->acls->isAdmin() && !$readable->isEmpty()) {
            $sql .= " AND {$readable->sql}";
            $params = [...$params, ...$readable->params];
        }
        $rows = [];
        foreach ($this->db->loadAll("{$sql} ORDER BY tag", $params) as $row) {
            $this->pages->cacheOwner($row);
            $rows[] = ['body' => PageBody::decode($row['body'] ?? null)] + $row;
        }

        return $rows;
    }
}
