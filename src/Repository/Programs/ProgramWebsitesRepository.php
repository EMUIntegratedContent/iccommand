<?php

namespace App\Repository\Programs;

use App\Entity\Programs\Programs;
use App\Entity\Programs\ProgramWebsites;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProgramWebsites>
 */
class ProgramWebsitesRepository extends ServiceEntityRepository{
	protected ObjectManager $em;

	public function __construct(ManagerRegistry $doctrine){
		parent::__construct($doctrine, ProgramWebsites::class);
		$this->em = $doctrine->getManager('programs');
	}

	public function getEntityManager(): \Doctrine\ORM\EntityManagerInterface
	{
		return $this->em;
	}

	public function getWebsiteEntity($id): ?ProgramWebsites{
		return $this->em->find(ProgramWebsites::class, $id);
	}

	public function getWebsiteByProg($progName): ?ProgramWebsites{
		// IMPORTANT: w.program refers to programs_programs.programs (not programs_programs.full_name)!!
		return $this->em->createQueryBuilder()
			->from(ProgramWebsites::class, 'w')
			->select('w')
			->where('w.program = :progName')
			->setParameter('progName', $progName)
			->getQuery()
			->getOneOrNullResult();
	}

	public function getWebsiteByProgramId(int $programId): ?ProgramWebsites{
		return $this->em->createQueryBuilder()
			->from(ProgramWebsites::class, 'w')
			->select('w')
			->innerJoin('w.programRef', 'p')
			->where('p.id = :programId')
			->setParameter('programId', $programId)
			->getQuery()
			->getOneOrNullResult();
	}

	/**
	 * Leftover websites: rows with the program's name that aren't linked to any program by ID.
	 * ProgramsRepository::getProgram() shows these as the program's website.
	 * @return ProgramWebsites[]
	 */
	public function getUnlinkedWebsitesByProg(string $progName): array{
		return $this->em->createQueryBuilder()
			->from(ProgramWebsites::class, 'w')
			->select('w')
			->where('w.program = :progName')
			->andWhere('w.programRef IS NULL')
			->orderBy('w.id', 'ASC')
			->setParameter('progName', $progName)
			->getQuery()
			->getResult();
	}

	public function paginatedWebsites(int $currentPage, int $pageSize): array{
		$offset = ($currentPage - 1) * $pageSize;
		// Do raw SQL because the JOIN on program_websites doesn't use FK relationship and thus confuses doctrine
		$websitesSql = "
			SELECT w.*, p.id AS prog_id
			FROM program_websites w
			LEFT JOIN program_programs p ON p.program = w.program
			ORDER BY w.url, w.program ASC
			LIMIT $offset, $pageSize
		";

		$websites = $this->em->getConnection()->executeQuery($websitesSql)->fetchAllAssociative();

		$numRows = $this->em->createQueryBuilder()
			->select('COUNT(w.id)')
			->from(ProgramWebsites::class, 'w')
			->getQuery()
			->getSingleScalarResult();

		return [
			'websites' => $websites,
			'totalRows' => $numRows
		];
	}

	public function searchResults($searchTerm): array{
		$websitesSql = "
			SELECT DISTINCT w.id, w.url, p.id AS prog_id, CONCAT(w.url,' -> ', p.full_name) AS display
			FROM program_websites w
			LEFT JOIN program_programs p ON p.full_name = w.program
				OR p.program = w.program
			WHERE w.program LIKE :searchTerm OR w.url LIKE :searchTerm
			ORDER BY w.url, w.program ASC
			LIMIT 30
		";

		return $this->em->getConnection()->executeQuery($websitesSql, ['searchTerm' => "%$searchTerm%"])->fetchAllAssociative();
	}
}
