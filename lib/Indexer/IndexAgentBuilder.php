<?php

namespace Phpactor\Indexer;

use Fidry\CpuCoreCounter\CpuCoreCounter;
use Phpactor\Filesystem\Domain\FilePath;
use Phpactor\Filesystem\Adapter\Simple\SimpleFileListProvider;
use Phpactor\Filesystem\Adapter\Simple\SimpleFilesystem;
use Phpactor\Filesystem\Domain\PathPatterns;
use Phpactor\Indexer\Adapter\Filesystem\FilesystemFileListProvider;
use Phpactor\Indexer\Adapter\Parallel\ParallelIndexJobFactory;
use Phpactor\Indexer\Adapter\Php\FileSearchIndex;
use Phpactor\Indexer\Adapter\Php\Serialized\FileRepository;
use Phpactor\Indexer\Adapter\Php\Serialized\SerializedIndex;
use Phpactor\Indexer\Adapter\Tolerant\TolerantIndexBuilder;
use Phpactor\Indexer\Adapter\Tolerant\TolerantIndexer;
use Phpactor\Indexer\Model\FileListProvider;
use Phpactor\Indexer\Model\FileListProvider\ChainFileListProvider;
use Phpactor\Indexer\Model\FileListProvider\DirtyFileListProvider;
use Phpactor\Indexer\Model\Index;
use Phpactor\Indexer\Model\IndexAccess;
use Phpactor\Indexer\Model\Index\SearchAwareIndex;
use Phpactor\Indexer\Model\RealIndexAgent;
use Phpactor\Indexer\Model\IndexBuilder;
use Phpactor\Indexer\Model\QueryClient;
use Phpactor\Indexer\Model\Indexer;
use Phpactor\Indexer\Model\RecordReferenceEnhancer;
use Phpactor\Indexer\Model\RecordReferenceEnhancer\NullRecordReferenceEnhancer;
use Phpactor\Indexer\Model\RecordSerializer;
use Phpactor\Indexer\Model\RecordSerializer\PhpSerializer;
use Phpactor\Indexer\Model\Record\ClassRecord;
use Phpactor\Indexer\Model\Record\ConstantRecord;
use Phpactor\Indexer\Model\Record\FunctionRecord;
use Phpactor\Indexer\Model\SearchClient\HydratingSearchClient;
use Phpactor\Indexer\Model\SearchIndex;
use Phpactor\Indexer\Model\SearchIndex\FilteredSearchIndex;
use Phpactor\Indexer\Model\SearchIndex\SearchIncludeIndex;
use Phpactor\Indexer\Model\SearchIndex\ValidatingSearchIndex;
use Phpactor\Indexer\Model\TestIndexAgent;
use Phpactor\TextDocument\FilesystemTextDocumentLocator;
use Phpactor\TextDocument\TextDocumentLocator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class IndexAgentBuilder
{
    /**
     * Based on testing the scaling starts to deminish around 6.
     */
    private const MAX_AUTO_WORKERS = 8;

    private RecordReferenceEnhancer $enhancer;

    /**
     * @var array<string>
     */
    private array $includePatterns = [
        '/**/*.php',
        '/**/*.phar',
    ];

    /**
     * @var array<string>
     */
    private array $stubPaths = [];

    /**
     * @var array<string>
     */
    private array $excludePatterns = [
    ];

    /**
     * @var array<TolerantIndexer>|null
     */
    private ?array $indexers = null;

    private bool $followSymlinks = false;

    /**
     * @var list<string>
     */
    private array $searchIncludePatterns = [];

    /**
     * @var list<string>
     */
    private array $supportedExtensions = ['php', 'phar'];

    /**
     * Max filesize to index in bytes. (Default 1MB)
     */
    private int $maxFileSizeToIndex = 1_000_000;

    private LoggerInterface $logger;

    private ?TextDocumentLocator $documentLocator = null;

    /**
     * Command used to spawn an index worker. Parallel indexing is disabled
     * while this is NULL.
     *
     * @var list<string>|null
     */
    private ?array $workerCommand = null;

    /**
     * Number of index workers to run, where 0 means "one per CPU" and 1 means
     * "do not parallelise".
     */
    private int $parallelWorkers = 0;

    private int $parallelMinimumFiles = 500;

    private function __construct(
        private string $indexRoot,
        private string $projectRoot,
    ) {
        $this->enhancer = new NullRecordReferenceEnhancer();
        $this->logger = new NullLogger();
    }

    public function setDocumentLocator(TextDocumentLocator $locator): self
    {
        $this->documentLocator = $locator;

        return $this;
    }

    public static function create(string $indexRootPath, string $projectRoot): self
    {
        return new self($indexRootPath, $projectRoot);
    }

    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    public function addStubPath(string $path): self
    {
        $this->stubPaths[] = $path;

        return $this;
    }

    public function setReferenceEnhancer(RecordReferenceEnhancer $enhancer): self
    {
        $this->enhancer = $enhancer;

        return $this;
    }

    public function buildAgent(): IndexAgent
    {
        return $this->buildTestAgent();
    }

    public function buildTestAgent(): TestIndexAgent
    {
        $index = $this->buildIndex();
        $search = $this->buildSearch($index);
        $index = new SearchAwareIndex($index, $search);
        $query = $this->buildQuery($index);
        $builder = $this->buildBuilder($index);
        $indexer = $this->buildIndexer($builder, $index);
        $search = new HydratingSearchClient($index, $search);

        return new RealIndexAgent($index, $query, $search, $indexer);
    }

    /**
     * @param array<TolerantIndexer> $indexers
     */
    public function setIndexers(array $indexers): self
    {
        $this->indexers = $indexers;

        return $this;
    }

    /**
     * @param array<string> $excludePatterns
     */
    public function setExcludePatterns(array $excludePatterns): self
    {
        $this->excludePatterns = $excludePatterns;

        return $this;
    }

    /**
     * @param array<string> $includePatterns
     */
    public function setIncludePatterns(array $includePatterns): self
    {
        $this->includePatterns = $includePatterns;

        return $this;
    }
    /**
     * @param list<string> $searchIncludePatterns
     */
    public function setSearchIncludePatterns(array $searchIncludePatterns): self
    {
        $this->searchIncludePatterns = $searchIncludePatterns;

        return $this;
    }


    /**
     * @param list<string> $supportedExtensions
     */
    public function setSupportedExtensions(array $supportedExtensions): self
    {
        $this->supportedExtensions = $supportedExtensions;

        return $this;
    }

    public function setFollowSymlinks(bool $followSymlinks): self
    {
        $this->followSymlinks = $followSymlinks;

        return $this;
    }

    /**
     * @param array<string> $stubPaths
     */
    public function setStubPaths(array $stubPaths): self
    {
        $this->stubPaths = $stubPaths;

        return $this;
    }

    public function setMaxFileSizeToIndex(int $maxFileSizeToIndex): self
    {
        $this->maxFileSizeToIndex = $maxFileSizeToIndex;

        return $this;
    }

    /**
     * @param list<string> $command
     */
    public function setWorkerCommand(array $command): self
    {
        $this->workerCommand = $command;

        return $this;
    }

    public function setParallelWorkers(int $parallelWorkers): self
    {
        $this->parallelWorkers = $parallelWorkers;

        return $this;
    }

    public function setParallelMinimumFiles(int $parallelMinimumFiles): self
    {
        $this->parallelMinimumFiles = $parallelMinimumFiles;

        return $this;
    }

    public function buildIndexBuilder(Index $index): IndexBuilder
    {
        return $this->buildBuilder($index);
    }

    private function buildIndex(): Index
    {
        $repository = new FileRepository(
            $this->indexRoot,
            $this->buildRecordSerializer(),
            $this->logger
        );

        return new SerializedIndex(
            $repository,
            $this->documentLocator ?? new FilesystemTextDocumentLocator(),
        );
    }

    private function buildQuery(Index $index): QueryClient
    {
        return new QueryClient(
            $index,
            $this->enhancer
        );
    }

    private function buildSearch(IndexAccess $index): SearchIndex
    {
        $search = new FileSearchIndex($this->indexRoot . '/search');
        $search = new ValidatingSearchIndex($search, $index, $this->logger);
        $search = new FilteredSearchIndex($search, [
            ClassRecord::RECORD_TYPE,
            FunctionRecord::RECORD_TYPE,
            ConstantRecord::RECORD_TYPE,
        ]);
        if ($this->searchIncludePatterns !== []) {
            $search = new SearchIncludeIndex($search, $this->searchIncludePatterns);
        }

        return $search;
    }

    private function buildBuilder(Index $index): IndexBuilder
    {
        if (null !== $this->indexers) {
            return new TolerantIndexBuilder($index, $this->indexers, $this->logger);
        }
        return TolerantIndexBuilder::create($index);
    }

    private function buildIndexer(IndexBuilder $builder, Index $index): Indexer
    {
        return new Indexer(
            $builder,
            $index,
            $this->buildFileListProvider(),
            $this->maxFileSizeToIndex,
            $this->buildDirtyTracker(),
            $this->buildParallelJobFactory($builder, $index),
        );
    }

    private function buildParallelJobFactory(IndexBuilder $builder, Index $index): ?ParallelIndexJobFactory
    {
        if (null === $this->workerCommand) {
            return null;
        }

        $workers = $this->parallelWorkers > 0 ? $this->parallelWorkers : self::autoWorkerCount();

        if ($workers < 2) {
            return null;
        }

        return new ParallelIndexJobFactory(
            $index,
            $builder,
            $this->workerCommand,
            $this->projectRoot,
            $workers,
            $this->parallelMinimumFiles,
            $this->maxFileSizeToIndex,
            $this->logger,
        );
    }

    private static function autoWorkerCount(): int
    {
        return min(
            (new CpuCoreCounter())->getCountWithFallback(1),
            self::MAX_AUTO_WORKERS
        );
    }

    private function buildFileListProvider(): FileListProvider
    {
        return new ChainFileListProvider(...$this->buildFileListProviders());
    }

    private function buildFilesystem(string $root, ?PathPatterns $patterns = null): SimpleFilesystem
    {
        return new SimpleFilesystem(
            FilePath::fromString($this->indexRoot),
            new SimpleFileListProvider(
                FilePath::fromString($root),
                $this->followSymlinks,
                $patterns,
            )
        );
    }

    private function buildRecordSerializer(): RecordSerializer
    {
        return new PhpSerializer();
    }

    /**
     * @return array<FileListProvider>
     */
    private function buildFileListProviders(): array
    {
        $providers = [
            new FilesystemFileListProvider(
                $this->buildFilesystem(
                    $this->projectRoot,
                    new PathPatterns($this->includePatterns, $this->excludePatterns)
                ),
                $this->includePatterns,
                $this->excludePatterns,
                $this->supportedExtensions,
            )
        ];

        foreach ($this->stubPaths as $stubPath) {
            $providers[] = new FilesystemFileListProvider(
                $this->buildFilesystem($stubPath)
            );
        }

        $providers[] = $this->buildDirtyTracker();

        return $providers;
    }

    private function buildDirtyTracker(): DirtyFileListProvider
    {
        return new DirtyFileListProvider($this->indexRoot . '/dirty');
    }
}
