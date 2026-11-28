<?php
declare(strict_types=1);
namespace NHK\Core\Application\Graph;
use NHK\Core\Contracts\Graph\{AuditSink,GraphReader,GraphRepository};
use NHK\Core\Domain\Graph\{EndpointTypeRegistry,GraphEdge,NodeReference,PredicateRegistry,RelationPolicy};
use NHK\Core\Graph\Exception\{InvalidRelationSourceType,InvalidRelationTargetType};
final class GraphService implements GraphReader {
    public function __construct(private GraphRepository $repository, private EndpointTypeRegistry $endpoints, private PredicateRegistry $predicates, private AuditSink $audit, private ?ClassificationHierarchyPolicy $hierarchy = null, private ?ClassifiedAsPolicy $classifiedAs = null, private ?SemanticEnrichmentRelationRegistry $semanticRelations = null) {}
    public function create(NodeReference $source, string $predicate, NodeReference $target): GraphEdge {
        $definition=$this->predicates->get($predicate); $source=$this->endpoints->assertExists($source); $target=$this->endpoints->assertExists($target);
        if ($definition->key === 'classified_as') ($this->classifiedAs ?? throw new \RuntimeException('CLASSIFIED_AS_POLICY_UNAVAILABLE'))->assertCandidate(['source_type' => $source->endpoint_type, 'scope' => $source->endpoint_type, 'target_type' => $target->endpoint_type, 'provenance' => 'EXPLICIT_USER_KNOWLEDGE']);
        RelationPolicy::assertCanCreate($definition->key, $source->endpoint_type, $target->endpoint_type);
        if ($definition->key === 'associated_with' && !($this->semanticRelations ?? new SemanticEnrichmentRelationRegistry())->allows($source->endpoint_type, $definition->key, $target->endpoint_type)) throw new \NHK\Core\Graph\Exception\UnapprovedRelationPair('Associated relation pair is not approved.');
        if (!$definition->allows($source->endpoint_type,$target->endpoint_type)) { if(!in_array($source->endpoint_type,$definition->allowed_source_types,true)) throw new InvalidRelationSourceType('Invalid relation source type.'); throw new InvalidRelationTargetType('Invalid relation target type.'); }
        if (!$definition->allow_self_relation && $source->key()===$target->key()) throw new InvalidRelationTargetType('Self relation is not allowed.');
        if ($definition->key === 'subtype_of') ($this->hierarchy ?? throw new \RuntimeException('CLASSIFICATION_HIERARCHY_POLICY_UNAVAILABLE'))->assertCanCreate($source, $target);
        $sourceNode = $this->repository->resolveNode($source);
        $targetNode = $this->repository->resolveNode($target);
        $existing = $this->repository->findEdge($source, $definition->key, $target);
        if ($existing !== null && $existing->isActive()) {
            $this->audit->record('RelationCreated', $existing);
            return $existing;
        }
        if ($definition->constraints['one_active_target_across_target_types'] ?? false) {
            foreach ((array) ($this->repository->outgoing($sourceNode, $definition->key, 0, 200, false)['items'] ?? []) as $candidate) {
                if ($candidate instanceof GraphEdge && $candidate->isActive() && $candidate->target->reference->key() !== $target->key()) {
                    throw new \NHK\Core\Graph\Exception\RelationCardinalityViolation('SPECIMEN_IDENTITY_CONFLICT');
                }
            }
        }
        $edge=$this->repository->createEdge($sourceNode,$definition,$targetNode); $this->audit->record('RelationCreated',$edge); return $edge;
    }
    public function findOutgoing(NodeReference $source, ?string $predicate=null, int $after=0, int $limit=50, bool $includeRetired=false, ?string $targetType=null): array { $ref=$this->endpoints->assertExists($source); $node=$this->repository->findNode($ref); return $node ? $this->repository->outgoing($node,$predicate,max(0,$after),min(200,max(1,$limit)),$includeRetired,$targetType) : ['items'=>[],'next_cursor'=>null]; }
    /** @return array<string,list<NodeReference>> */
    public function outgoingTargetsForKeys(string $sourceType, array $keys, string $predicate): array
    {
        $this->predicates->get($predicate);
        if (count($keys) > 100) throw new \InvalidArgumentException('GRAPH_BATCH_TOO_LARGE');
        if (is_callable([$this->repository, 'outgoingTargetsForKeys'])) {
            return $this->repository->outgoingTargetsForKeys($sourceType, $keys, $predicate);
        }

        $result = [];
        foreach ($keys as $key) {
            $cursor = 0;
            do {
                $page = $this->findOutgoing(new NodeReference($sourceType, $key), $predicate, $cursor, 200);
                foreach ($page['items'] as $edge) $result[$key][] = $edge->target->reference;
                $cursor = $page['next_cursor'];
            } while ($cursor !== null);
            $result[$key] ??= [];
        }
        return $result;
    }

    public function findIncoming(NodeReference $target, ?string $predicate=null, int $after=0, int $limit=50, bool $includeRetired=false, ?string $sourceType=null): array { $ref=$this->endpoints->assertExists($target); $node=$this->repository->findNode($ref); return $node ? $this->repository->incoming($node,$predicate,max(0,$after),min(200,max(1,$limit)),$includeRetired,$sourceType) : ['items'=>[],'next_cursor'=>null]; }
    public function findEdge(NodeReference $source,string $predicate,NodeReference $target): ?GraphEdge { $this->predicates->get($predicate); return $this->repository->findEdge($this->endpoints->assertExists($source),$predicate,$this->endpoints->assertExists($target)); }
    public function findByUuid(string $uuid): ?GraphEdge { return $this->repository->findByUuid($uuid); }
    public function retire(string $uuid,int $expectedRevision): GraphEdge { $edge=$this->repository->findByUuid($uuid); if(!$edge) throw new \NHK\Core\Graph\Exception\EndpointNotFound('Edge not found.'); $out=$this->repository->retire($edge,$expectedRevision); $this->audit->record('RelationRetired',$out); return $out; }
    public function reactivate(string $uuid,int $expectedRevision): GraphEdge { $edge=$this->repository->findByUuid($uuid); if(!$edge) throw new \NHK\Core\Graph\Exception\EndpointNotFound('Edge not found.'); $out=$this->repository->reactivate($edge,$expectedRevision); $this->audit->record('RelationReactivated',$out); return $out; }
}
