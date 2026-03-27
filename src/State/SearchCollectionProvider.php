<?php

declare(strict_types=1);

namespace PsychedCms\Cqrs\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use PsychedCms\Elasticsearch\Client\ElasticsearchClientInterface;
use PsychedCms\Elasticsearch\Index\IndexNameResolver;
use PsychedCms\Elasticsearch\Indexing\EntityMetadataReader;
use PsychedCms\Search\Search\SearchServiceInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final class SearchCollectionProvider implements ProviderInterface
{
    public function __construct(
        private readonly ProviderInterface $decorated,
        private readonly EntityMetadataReader $metadataReader,
        private readonly SearchServiceInterface $searchService,
        private readonly ElasticsearchClientInterface $esClient,
        private readonly IndexNameResolver $nameResolver,
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly Pagination $pagination,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $resourceClass = $operation->getClass();

        if ($resourceClass === null || !$this->metadataReader->isIndexed($resourceClass)) {
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        if (!$this->shouldUseElasticsearch($resourceClass)) {
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        $clientType = $request->headers->get('X-Client-Type', 'public');
        $searchQuery = $request->query->get('search', '');

        // CQRS logic:
        // - Public requests always go to ES
        // - Admin with search param goes to ES
        // - Admin without search goes to Doctrine
        if ($clientType === 'admin' && $searchQuery === '') {
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        // Check ES availability
        if (!$this->esClient->isAvailable()) {
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        $locale = $request->query->get('locale', $request->getLocale());
        $query = $searchQuery !== '' ? $searchQuery : ($request->query->get('q', '') ?: '');

        // Use API Platform's Pagination service for consistent page/limit resolution
        $context['filters'] = $request->query->all();
        [$page, , $perPage] = $this->pagination->getPagination($operation, $context);

        // Build filters from request params (facets + geo)
        $filters = $this->extractFilters($request, $resourceClass);
        $lat = $request->query->get('lat');
        $lng = $request->query->get('lng');
        if ($lat !== null && $lng !== null) {
            $filters['_geo'] = [
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'distance' => $request->query->get('distance', '25'),
            ];
        }

        try {
            $searchResult = $this->searchService->search(
                $resourceClass,
                $query,
                $locale,
                $page,
                $perPage,
                $filters
            );
        } catch (\Throwable) {
            // Fall back to Doctrine if ES search fails (e.g. missing index)
            return $this->decorated->provide($operation, $uriVariables, $context);
        }

        // Hydrate from Doctrine by IDs to get full entities
        $entities = $this->hydrateFromIds($resourceClass, $searchResult->items);

        return new TraversablePaginator(
            new \ArrayIterator($entities),
            (float) $page,
            (float) $perPage,
            (float) $searchResult->total,
        );
    }

    /**
     * Extract facet filter params from the request (e.g. venue[]=X, genres[]=Y).
     * Skips internal params like page, perPage, locale, search, q, lat, lng, distance, order.
     *
     * @return array<string, list<string>>
     */
    private function extractFilters(\Symfony\Component\HttpFoundation\Request $request, string $resourceClass): array
    {
        $skip = ['page', 'perPage', 'pageSize', 'itemsPerPage', 'locale', 'search', 'q', 'lat', 'lng', 'distance', 'order', 'locationName', 'view', 'globalLoc'];
        $dateOperatorMap = ['after' => 'gte', 'before' => 'lte', 'strictly_after' => 'gt', 'strictly_before' => 'lt'];
        $filters = [];

        foreach ($request->query->all() as $key => $value) {
            if (\in_array($key, $skip, true)) {
                continue;
            }

            // API Platform date filter: field[after]=X, field[before]=X, etc.
            if (\is_array($value) && $value !== []) {
                $dateOps = [];
                $remaining = [];
                foreach ($value as $op => $v) {
                    if (isset($dateOperatorMap[$op]) && \is_string($v)) {
                        $dateOps[$dateOperatorMap[$op]] = $v;
                    } else {
                        $remaining[] = $v;
                    }
                }

                if ($dateOps !== []) {
                    $esField = $this->snakeToCamel($key);
                    $filters['_dateRanges'][$esField] = $dateOps;
                }

                if ($remaining !== []) {
                    $filters[$key] = array_values($remaining);
                }
                continue;
            }

            // Scalar string filter: field=value
            if (\is_string($value) && $value !== '') {
                $filters[$key] = [$value];
            }
        }

        return $filters;
    }

    private function snakeToCamel(string $input): string
    {
        return lcfirst(str_replace('_', '', ucwords($input, '_')));
    }

    private function shouldUseElasticsearch(string $resourceClass): bool
    {
        try {
            $this->nameResolver->resolve($resourceClass);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array<object>
     */
    private function hydrateFromIds(string $resourceClass, array $items): array
    {
        if ($items === []) {
            return [];
        }

        // Extract IDs from search results
        $ids = [];
        foreach ($items as $item) {
            // Parse the document ID: {type}_{id}_{locale}
            $parts = explode('_', $item->id);
            if (\count($parts) >= 2) {
                $ids[] = $parts[\count($parts) - 2]; // second to last is the entity ID
            }
        }

        $ids = array_unique($ids);

        if ($ids === []) {
            return [];
        }

        $repository = $this->entityManager->getRepository($resourceClass);
        $entities = $repository->findBy(['id' => $ids]);

        // Preserve search result ordering
        $entityMap = [];
        foreach ($entities as $entity) {
            if (method_exists($entity, 'getId')) {
                $entityMap[(string) $entity->getId()] = $entity;
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($entityMap[(string) $id])) {
                $ordered[] = $entityMap[(string) $id];
            }
        }

        return $ordered;
    }
}
