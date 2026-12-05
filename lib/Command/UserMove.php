<?php

declare(strict_types=1);

namespace OCA\MetaData\Command;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * meta_data:user-move export|import|release <user> [file]
 *
 * Moving a user to another node (files_sharding:user:move): the metadata values of
 * the user's files (meta_data_docKeys) are stored against file ids and tag/field ids,
 * all of which differ on the new node. Exported by file path, tag name and field name;
 * imported against the new node's ids. Tag schemas are not moved: they are the same
 * on every node (tag sync). release removes the values from the old node.
 */
class UserMove extends Command {
	public function __construct(private IDBConnection $db) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('meta_data:user-move')
			->setDescription('Export, import or release the metadata values of a user\'s files (used by files_sharding:user:move)')
			->addArgument('action', InputArgument::REQUIRED, 'export | import | release')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addArgument('file', InputArgument::OPTIONAL, 'JSON file to write (export) or read (import)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$file = (string)$input->getArgument('file');
		$storage = $this->storageId($uid);
		switch ((string)$input->getArgument('action')) {
			case 'export':
				$values = $storage === null ? [] : $this->export($storage);
				file_put_contents($file, json_encode(['values' => $values], JSON_INVALID_UTF8_SUBSTITUTE));
				$output->writeln(count($values) . ' metadata values');
				return 0;
			case 'import':
				$d = json_decode((string)file_get_contents($file), true);
				if ($storage === null || !is_array($d)) {
					$output->writeln('No home storage here, or unreadable file');
					return 1;
				}
				[$msg, $complete] = $this->import($storage, $d['values'] ?? []);
				$output->writeln($msg);
				// Incomplete = values would be lost: the move must stop before the old node releases them.
				return $complete ? 0 : 1;
			case 'release':
				$n = 0;
				if ($storage !== null) {
					foreach (array_chunk($this->fileIds($storage), 500) as $chunk) {
						$qb = $this->db->getQueryBuilder();
						$qb->delete('meta_data_docKeys')->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
						$n += $qb->executeStatement();
					}
				}
				$output->writeln("removed {$n} metadata values");
				return 0;
		}
		$output->writeln('Action must be export, import or release');
		return 1;
	}

	private function storageId(string $uid): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('numeric_id')->from('storages')->where($qb->expr()->eq('id', $qb->createNamedParameter('home::' . $uid)));
		$v = $qb->executeQuery()->fetchOne();
		return $v === false ? null : (int)$v;
	}

	/** @return int[] */
	private function fileIds(int $storage): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')->from('filecache')->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)));
		return array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
	}

	private function export(int $storage): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.path', 't.name AS tag', 'k.name AS field', 'd.value')
			->from('meta_data_docKeys', 'd')
			->innerJoin('d', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'd.fileid'))
			->innerJoin('d', 'systemtag', 't', $qb->expr()->eq('t.id', 'd.tagid'))
			->innerJoin('d', 'meta_data_keys', 'k', $qb->expr()->eq('k.id', 'd.keyid'))
			->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)));
		$r = $qb->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return $rows;
	}

	/** @return array{0:string,1:bool} message, complete */
	private function import(int $storage, array $values): array {
		// Tag and field ids here, by name.
		$tags = [];
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('id', 'name')->from('systemtag')->executeQuery();
		while ($row = $r->fetch()) {
			$tags[(string)$row['name']] ??= (int)$row['id'];
		}
		$r->closeCursor();
		$keys = [];
		$qb = $this->db->getQueryBuilder();
		$r = $qb->select('id', 'tagid', 'name')->from('meta_data_keys')->executeQuery();
		while ($row = $r->fetch()) {
			$keys[$row['tagid'] . "\0" . $row['name']] = (int)$row['id'];
		}
		$r->closeCursor();
		$ids = [];
		foreach (array_chunk(array_values(array_unique(array_column($values, 'path'))), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid', 'path')->from('filecache')
				->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('path_hash', $qb->createNamedParameter(array_map('md5', $chunk), IQueryBuilder::PARAM_STR_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$ids[(string)$row['path']] = (int)$row['fileid'];
			}
			$r->closeCursor();
		}

		$done = 0;
		$skipped = [];
		$this->db->beginTransaction();
		try {
			foreach ($values as $v) {
				$fid = $ids[$v['path']] ?? null;
				$tid = $tags[$v['tag']] ?? null;
				$kid = $tid !== null ? ($keys[$tid . "\0" . $v['field']] ?? null) : null;
				if ($fid === null || $kid === null) {
					$skipped[] = $fid === null ? 'file ' . $v['path'] : "field {$v['tag']}/{$v['field']}";
					continue;
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('meta_data_docKeys')
					->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fid, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->eq('keyid', $qb->createNamedParameter($kid, IQueryBuilder::PARAM_INT)))
					->executeStatement();
				$qb = $this->db->getQueryBuilder();
				$qb->insert('meta_data_docKeys')->values([
					'fileid' => $qb->createNamedParameter($fid, IQueryBuilder::PARAM_INT),
					'tagid'  => $qb->createNamedParameter($tid, IQueryBuilder::PARAM_INT),
					'keyid'  => $qb->createNamedParameter($kid, IQueryBuilder::PARAM_INT),
					'value'  => $qb->createNamedParameter((string)$v['value']),   // as stored (already encoded)
				])->executeStatement();
				$done++;
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$msg = "{$done} metadata values";
		if ($skipped !== []) {
			$msg .= '; ' . count($skipped) . ' could not be placed (' . implode(', ', array_slice(array_unique($skipped), 0, 5)) . ')'
				. ' - a missing field means the tag schemas differ between the nodes (tag sync)';
		}
		return [$msg, $skipped === []];
	}
}
