<?php

namespace App\Service;

use App\Entity\Recipe;
use App\Entity\User;
use App\Repository\RatingRepository;

class RecipeService
{
    public function __construct(
        private RatingRepository $ratingRepository
    ) {}
    /**
     * 🍽️ Sérialise une recette COMPLÈTE avec tous ses détails (pour GET /{id})
     * Utilisé pour afficher les détails d'une recette
     */
    public function serializeRecipe(Recipe $recipe, ?User $user = null): array
    {
        return [
            // ============= INFORMATIONS DE BASE =============
            'id' => $recipe->getId(),
            'name' => $recipe->getName(),
            'slug' => $recipe->getSlug(),
            'description' => $recipe->getDescription(),
            'image' => $recipe->getImage(),
            'servings' => $recipe->getServings(),

            // ============= TIMING DE CUISSON =============
            'timing' => [
                'duration' => $recipe->getDuration(), // Cuisson
                'prep_time' => $recipe->getTime(), // Préparation
                'total_time' => ($recipe->getDuration() ?? 0) + ($recipe->getTime() ?? 0), // Total
            ],

            // ============= CATÉGORISATION =============
            'difficulty' => $recipe->getDifficulty(), // easy, medium, hard
            'is_public' => $recipe->isPublic(),
            'is_draft' => $recipe->isDraft(),
            'dish_type' => $recipe->getDishType(), // pasta, salad, etc.
            'is_public' => $recipe->isPublic(), // Visibilité publique
            'is_draft' => $recipe->isDraft(), // Statut brouillon

            // ============= ÉTAPES DE PRÉPARATION =============
            'steps' => $recipe->getSteps() ?? [], // Étapes de préparation

            // ============= TIMESTAMPS =============
            'timestamps' => [
                'created_at' => $recipe->getCreatedAt()?->format('Y-m-d H:i:s'),
                'updated_at' => $recipe->getUpdatedAt()?->format('Y-m-d H:i:s'),
            ],

            // ============= AUTEUR =============
            'author' => $recipe->getUser() ? [
                'id' => $recipe->getUser()->getId(),
                'name' => $recipe->getUser()->getFirstname() . ' ' . $recipe->getUser()->getLastname(),
            ] : null,

            // ============= CONTENU NUTRITIONNEL =============
            'nutrition' => [
                'diets' => array_map(fn($diet) => [
                    'id' => $diet->getId(),
                    'name' => $diet->getName(),
                ], $recipe->getDietsHasRecipe()->toArray()),
                
                'ingredients' => array_map(fn($recipeIngredient) => [
                    'id' => $recipeIngredient->getIngredient()->getId(),
                    'name' => $recipeIngredient->getIngredient()->getName(),
                    'quantity' => $recipeIngredient->getQuantity(),
                    'unit' => $recipeIngredient->getUnit() ? [
                        'id' => $recipeIngredient->getUnit()->getId(),
                        'name' => $recipeIngredient->getUnit()->getName(),
                        'symbol' => $recipeIngredient->getUnit()->getSymbol(),
                    ] : $recipeIngredient->getUnitLabel(),
                    'macros' => [
                        'energy_kcal'     => $recipeIngredient->getIngredient()->getEnergy100g(),
                        'proteins_g'      => $recipeIngredient->getIngredient()->getProteins100g(),
                        'carbohydrates_g' => $recipeIngredient->getIngredient()->getCarbohydrates100g(),
                        'fat_g'           => $recipeIngredient->getIngredient()->getFat100g(),
                    ],
                ], $recipe->getRecipeIngredients()->toArray()),
                'totals' => $this->computeNutritionTotals($recipe),
            ],

            // ============= ENGAGEMENT =============
            'engagement' => [
                'favorites_count' => $recipe->getUserRecipePreferences()?->count() ?? 0, // Nombre de favoris
                'is_favorited' => $user ? $user->getUserRecipePreferences()->contains($recipe) : false, // Est en favoris par l'utilisateur
            ],

            // ============= RATINGS & COMMENTAIRES =============
            'ratings' => $this->serializeRecipeRatings($recipe),
        ];
    }

    /**
     * 📊 Sérialise les ratings d'une recette avec stats et commentaires
     */
    private function serializeRecipeRatings(Recipe $recipe): array
    {
        $stats = $this->ratingRepository->getStatsForRecipe($recipe);
        $ratingList = $this->ratingRepository->findByRecipeWithUser($recipe);

        return [
            'stats' => $stats, // Moyenne, count, distribution
            'comments' => array_map(function($rating) {
                return [
                    'id' => $rating->getId(),
                    'rating' => $rating->getRating(),
                    'comment' => $rating->getComment(),
                    'user' => [
                        'id' => $rating->getUser()->getId(),
                        'name' => $rating->getUser()->getFirstname() . ' ' . $rating->getUser()->getLastname(),
                    ],
                    'created_at' => $rating->getCreatedAt()->format('Y-m-d H:i:s'),
                    'updated_at' => $rating->getUpdatedAt()->format('Y-m-d H:i:s'),
                ];
            }, $ratingList),
        ];
    }

    /**
     * 📋 Sérialise une recette en version MINIMALISTE (pour les listes /search, /favorites)
     * Utilisé pour les listes - données réduites pour performancer
     */
    public function serializeRecipeMinimal(Recipe $recipe): array
    {
                $ratingStats = $this->ratingRepository->getStatsForRecipe($recipe);

        return [
            'id' => $recipe->getId(),
            'name' => $recipe->getName(),
            'slug' => $recipe->getSlug(),
            'image' => $recipe->getImage(),
            'description' => $recipe->getDescription(),
            'servings' => $recipe->getServings(),
            'difficulty' => $recipe->getDifficulty(),

            'timestamps' => [
                'created_at' => $recipe->getCreatedAt()?->format('Y-m-d H:i:s'),
                'updated_at' => $recipe->getUpdatedAt()?->format('Y-m-d H:i:s'),
            ],

            'timing' => [
                'duration' => $recipe->getDuration(),
                'prep_time' => $recipe->getTime(),
            ],

            'ingredients' => array_map(fn($recipeIngredient) => [
                'id' => $recipeIngredient->getIngredient()->getId(),
                'name' => $recipeIngredient->getIngredient()->getName(),
                'quantity' => $recipeIngredient->getQuantity(),
                'unit' => $recipeIngredient->getUnit() ? [
                    'id' => $recipeIngredient->getUnit()->getId(),
                    'name' => $recipeIngredient->getUnit()->getName(),
                    'symbol' => $recipeIngredient->getUnit()->getSymbol(),
                ] : null,
            ], $recipe->getRecipeIngredients()->toArray()),

            'author' => $recipe->getUser()->getFirstname() . ' ' . $recipe->getUser()->getLastname(),

            'favorites_count' => $recipe->getUserRecipePreferences()?->count() ?? 0,

            'ratings' => [
                'stats' => [
                    'average' => round((float) ($ratingStats['average'] ?? 0), 1),
                    'count' => (int) ($ratingStats['count'] ?? 0),
                ]
            ],
        ];
    }

    private function computeNutritionTotals(Recipe $recipe): array
    {
        $kcal = $proteins = $carbs = $fat = 0.0;

        foreach ($recipe->getRecipeIngredients() as $ri) {
            $ing = $ri->getIngredient();
            $qty = $ri->getQuantity() ?? 0;
            $kcal     += ($ing->getEnergy100g()        ?? 0) * $qty / 100;
            $proteins += ($ing->getProteins100g()       ?? 0) * $qty / 100;
            $carbs    += ($ing->getCarbohydrates100g()  ?? 0) * $qty / 100;
            $fat      += ($ing->getFat100g()            ?? 0) * $qty / 100;
        }

        return [
            'energy_kcal'     => round($kcal),
            'proteins_g'      => round($proteins, 1),
            'carbohydrates_g' => round($carbs, 1),
            'fat_g'           => round($fat, 1),
        ];
    }

    /**
     *  Filtre les recettes selon la blacklist d'ingrédients et les régimes de l'utilisateur
     *
     * @param Recipe[] $recipes
     * @return Recipe[]
     */
    public function filterRecipesForUser(array $recipes, User $user): array
    {
        $blacklistedIngredientIds = $user->getUserIngredientsBlacklist()
            ->map(fn($ingredient) => $ingredient->getId())
            ->toArray();

        $userDietIds = $user->getDiets()
            ->map(fn($diet) => $diet->getId())
            ->toArray();

        return array_values(array_filter($recipes, function (Recipe $recipe) use ($blacklistedIngredientIds, $userDietIds) {

            // 1. Exclure les recettes contenant un ingrédient blacklisté
            if (!empty($blacklistedIngredientIds)) {
                foreach ($recipe->getRecipeIngredients() as $recipeIngredient) {
                    $ingredientId = $recipeIngredient->getIngredient()?->getId();
                    if ($ingredientId !== null && in_array($ingredientId, $blacklistedIngredientIds)) {
                        return false;
                    }
                }
            }

            // 2. Filtrer par régime : compatibilité avec au moins un régime de l'utilisateur
            // Les recettes sans régime associé sont toujours affichées (recettes génériques)
            if (!empty($userDietIds)) {
                $recipeDietIds = $recipe->getDietsHasRecipe()
                    ->map(fn($diet) => $diet->getId())
                    ->toArray();

                if (!empty($recipeDietIds) && empty(array_intersect($userDietIds, $recipeDietIds))) {
                    return false;
                }
            }

            return true;
        }));
    }
    /**
 * Trie les recettes : en premier celles dont le nombre de portions
 * correspond au nombre de personnes de l'utilisateur
 *
 * @param Recipe[] $recipes
 * @return Recipe[]
 */
public function sortRecipesByUserPersonCount(array $recipes, User $user): array
{
    $userCount = $user->getPersonCount()?->getCount();

    if ($userCount === null) {
        return $recipes;
    }

    usort($recipes, function (Recipe $a, Recipe $b) use ($userCount) {
        $aMatches = $a->getServings() === $userCount ? 0 : 1;
        $bMatches = $b->getServings() === $userCount ? 0 : 1;

        return $aMatches <=> $bMatches;
    });

    return $recipes;
}
}