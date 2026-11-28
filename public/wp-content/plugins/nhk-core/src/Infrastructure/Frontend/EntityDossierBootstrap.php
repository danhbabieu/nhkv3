<?php
declare(strict_types=1);

namespace NHK\Core\Infrastructure\Frontend;

use NHK\Core\Application\Entity\{BrandDossierProjection, ClockTypeDossierProjection, EntityMediaProjection, MusicDossierProjection, PublicEntityEligibilityPolicy, PublicIdentityContract, PublicRouteResolver, SemanticDossierQuery};
use NHK\Core\Application\Graph\{BrandAggregationQuery, ClockTypeDerivedRelationshipQuery, ClockTypeHierarchyProjection, GraphService, PredicateTraversalPolicy, RelatedSemanticQuery, StructuralContextQuery};
use NHK\Core\Application\Knowledge\{EntityKnowledgeProjection, PublicResearchSourceDisplayPolicy};
use NHK\Core\Application\Media\{PublicMediaAssetDelivery, PublicMediaGalleryQuery, SemanticSuitabilityPolicy};
use NHK\Core\Domain\Authority\{AuthorityEntity, CanonicalEntityTypeCatalog, EntityTypeRegistry};
use NHK\Core\Domain\Graph\{EndpointTypeRegistry, PredicateRegistry};
use NHK\Core\Infrastructure\Authority\WpdbAuthorityRepository;
use NHK\Core\Infrastructure\Graph\{CoreEndpointResolverRegistrar, WpdbAuditSink, WpdbGraphRepository};
use NHK\Core\Infrastructure\Knowledge\{WpdbEvidenceRepository, WpdbKnowledgeRepository, WpdbSourceRepository};
use NHK\Core\Infrastructure\Media\{WpdbMediaAssetRepository, WpdbMediaRepository, WpdbMediaUsageRepository};
use NHK\Core\Infrastructure\Media\WpdbArticleMediaBlueprintRepository;
use NHK\Core\Infrastructure\Video\WpdbVideoRepository;
use NHK\Core\Shared\Migration\MigrationStatus;

/**
 * Registers detail-only public dossier projection on the established entity
 * enrichment hook. No archive query, semantic owner, or persistence path is
 * changed by this bootstrap.
 */
final class EntityDossierBootstrap
{
    public static function boot(): void
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb) || !function_exists('add_filter')) return;

        $types = new EntityTypeRegistry();
        CanonicalEntityTypeCatalog::registerInto($types);
        $authority = new WpdbAuthorityRepository($wpdb);
        $media = new WpdbMediaRepository($wpdb);
        $assets = new WpdbMediaAssetRepository($wpdb);
        $usages = new WpdbMediaUsageRepository($wpdb);
        $videos = new WpdbVideoRepository($wpdb);
        $claims = new WpdbKnowledgeRepository($wpdb);
        $sources = new WpdbSourceRepository($wpdb);
        $evidence = new WpdbEvidenceRepository($wpdb);

        $endpoints = new EndpointTypeRegistry();
        CoreEndpointResolverRegistrar::register($endpoints, $types, $authority, $media, $videos, $claims, $sources, $evidence);
        $predicates = new PredicateRegistry();
        $graph = new GraphService(new WpdbGraphRepository($wpdb), $endpoints, $predicates, new WpdbAuditSink());
        $contexts = new StructuralContextQuery($graph, $authority);
        $routes = new PublicRouteResolver($authority, $types, $contexts);
        $eligibility = new PublicEntityEligibilityPolicy($authority, $types, $routes, $contexts);
        $brandAggregation = new BrandAggregationQuery($graph, $authority, $types, $routes, $eligibility);
        $entityMedia = new EntityMediaProjection($media, $assets, $usages, new SemanticSuitabilityPolicy(), new WpdbArticleMediaBlueprintRepository($wpdb));
        $entityKnowledge = new EntityKnowledgeProjection($claims, $evidence, $sources, new MigrationStatus(), new PublicResearchSourceDisplayPolicy());
        $relations = new RelatedSemanticQuery($graph, new PredicateTraversalPolicy($predicates));
        $dossier = new SemanticDossierQuery(
            $authority,
            $types,
            new PublicIdentityContract($types),
            $eligibility,
            $routes,
            $relations,
            $entityKnowledge,
            $entityMedia,
            $media,
            $videos,
            null,
            new PublicMediaGalleryQuery($media, $assets),
            graph: $graph,
        );
        $clockTypeDossier = new ClockTypeDossierProjection(
            new ClockTypeHierarchyProjection($authority, $graph),
            new ClockTypeDerivedRelationshipQuery($graph, $authority),
            routes: $routes,
            identities: new PublicIdentityContract($types),
            authority: $authority,
        );
        $brandProjection = new BrandDossierProjection();
        $publicMediaDelivery = PublicMediaAssetDelivery::fromEnvironment($assets, $media);
        $musicProjection = new MusicDossierProjection(
            audioDelivery: $publicMediaDelivery === null ? null : static fn (string $assetId): ?array => $publicMediaDelivery->publicAudioReference($assetId),
        );

        add_filter('nhk_v3_entity_detail_projection', static function (array $value, AuthorityEntity $entity) use ($dossier, $clockTypeDossier, $brandAggregation, $brandProjection, $musicProjection): array {
            $baseDossier = is_array($value['dossier'] ?? null) && (($value['dossier']['status'] ?? '') !== '') ? $value['dossier'] : $dossier->forEntity($entity);
            $value['dossier'] = $clockTypeDossier->forEntity($entity, $baseDossier);
            if ($entity->entityType === 'brand' && ($value['dossier']['status'] ?? '') === 'AVAILABLE') {
                $value['dossier'] = $brandProjection->merge($value['dossier'], $brandAggregation->forBrand($entity->canonicalId));
            }
            if ($entity->entityType === 'music' && ($value['dossier']['status'] ?? '') === 'AVAILABLE') {
                $packet = apply_filters('nhk_v3_music_reference_packet', null, $entity, $value['dossier']);
                if (!is_array($packet)) {
                    $editions = is_array($entity->payload['score_editions'] ?? null) ? $entity->payload['score_editions'] : [];
                    foreach ($editions as $edition) {
                        if (!is_array($edition) || ($edition['canonical_status'] ?? '') !== 'VERIFIED_SCORE_EDITION' || ($edition['rights_status'] ?? '') !== 'CLEARED') continue;
                        $packet = ['score' => $edition];
                        break;
                    }
                }
                $value['dossier'] = $musicProjection->forEntity($entity, $value['dossier'], is_array($packet) ? $packet : null);
            }
            if (($value['_nhk_dictionary_owner_projection'] ?? false) !== true && $entity->entityType === 'product' && ($value['dossier']['status'] ?? '') === 'AVAILABLE'
                && ($specimen = $dossier->listedPublicSpecimen($entity)) !== null) {
                $dictionaryLink = apply_filters('nhk_v3_public_specimen_dictionary_link', null, $specimen);
                if (is_array($dictionaryLink)) $value['dossier']['linked_specimen_dictionary'] = $dictionaryLink;
            }
            return $value;
        }, 20, 2);
    }
}
