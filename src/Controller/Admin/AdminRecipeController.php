<?php
namespace App\Controller\Admin;

use App\Entity\Diet;
use App\Entity\Ingredient;
use App\Entity\Recipe;
use App\Entity\Units;
use App\Repository\RecipeRepository;
use App\Service\UserDataService;
use App\Service\DataService;
use App\Service\UserManager;
use App\Service\RecipeService;
use App\Service\RecipeSearchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\User;
use App\Service\IngredientMatcherService;
use Psr\Log\LoggerInterface;

#[Route('/admin/recipes', name: 'admin_recipe_')]
class AdminRecipeController extends AbstractController
{
    public function __construct(
        private UserManager $userManager,
        private RecipeService $recipeService,
        private UserDataService $userDataService,
        private DataService $dataService,
        private RecipeSearchService $recipeSearchService,
        private EntityManagerInterface $em,
        private IngredientMatcherService $ingredientMatcher,
        private LoggerInterface $logger,
    ) {}

    /** Une recette est visible si elle est publique, ou si on en est l'auteur (ou admin). */
    private function isVisible(Recipe $recipe): bool
    {
        return $recipe->isPublic() === true
            || $this->userManager->canAccessUserId($recipe->getUser()?->getId());
    }

    private function notFound(): Response
    {
        return $this->json(['error' => 'Recette introuvable'], Response::HTTP_NOT_FOUND);
    }

    /** URL d'image acceptable : http(s) uniquement, taille de la colonne. Refuse javascript:, data:, etc. */
    private function isValidImageUrl(mixed $url): bool
    {
        if ($url === '' || $url === null) {
            return true;
        }
        if (!is_string($url) || strlen($url) > 255 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * Retourne une réponse JSON avec le header X-User-Id
     */
    private function buildSlug(string $name): string
    {
        $slug = mb_strtolower($name, 'UTF-8');
        $slug = strtr($slug, ['à'=>'a','â'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
                               'î'=>'i','ï'=>'i','ô'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim($slug, '-') . '-' . substr(uniqid(), -6);
    }

    private function jsonWithUserId($data, int $statusCode = 200): Response
    {
        $response = $this->json($data, $statusCode);
        $user = $this->getUser();
        if ($user instanceof User) {
            $response->headers->set('X-User-Id', (string) $user->getId());
        }
        return $response;
    }

    // ============= ROUTES SPÉCIFIQUES (AVANT {id}) =============
    // IMPORTANT: Les routes spécifiques DOIVENT être avant /{id} sinon /create sera matchée par /{id}!

    /**
     * GET /admin/recipes
     * Liste toutes les recettes publiques
     */
   #[Route('/index', name: 'index', methods: ['GET'])]
    public function index(Request $request, RecipeRepository $recipeRepository): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        $recipes  = $recipeRepository->findVisibleTo($user);
        $filtered = $this->recipeService->filterRecipesForUser($recipes, $user);
        $sorted   = $this->recipeService->sortRecipesByUserPersonCount($filtered, $user);
        $data     = array_map(fn(Recipe $r) => $this->recipeService->serializeRecipe($r, $user), $sorted);

        return $this->jsonWithUserId($data);
    }
    
    /**
     * GET /admin/recipes/search?difficulty=easy&dish_type=pasta
     * Recherche avancée avec filtres multiples
     */
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        // Appeler le service de recherche
        $result = $this->recipeSearchService->searchRecipes($user, $request);
        return $this->jsonWithUserId($result['data'], 200);
    }

    /**
     * POST /admin/recipes/create
     * Créer une nouvelle recette
     * Body: { name, description, servings, is_public, difficulty?, time?, duration?, dish_type?, ingredients?, diet_ids? }
     */
    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->json(['error' => 'Non authentifié'], 401);
        }

        // VALIDATION des champs obligatoires

    $isDraft = $data['is_draft'] ?? false;

    if (!is_bool($isDraft)) {
        return $this->json([
            'success' => false,
            'error' => "Le champ 'is_draft' doit être un booléen"
        ], 400);
    }

    // Une recette normale conserve ses champs obligatoires.
    if (!$isDraft) {
        $required = ['name', 'description', 'servings', 'is_public'];

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                return $this->json([
                    'success' => false,
                    'error' => "Le champ '$field' est obligatoire"
                ], 400);
            }
        }
    }

    // Un brouillon peut être enregistré sans nom ni description.
    // Les valeurs par défaut respectent les contraintes de la base.
    $name = $data['name'] ?? '';
    $description = $data['description'] ?? '';
    $servings = $data['servings'] ?? 1;

    if (!is_string($name) || mb_strlen($name) > 255 || (!$isDraft && trim($name) === '')) {
        return $this->json([
            'success' => false,
            'error' => "Le champ 'name' est invalide"
        ], 400);
    }

    if (!is_string($description)) {
        return $this->json([
            'success' => false,
            'error' => "Le champ 'description' est invalide"
        ], 400);
    }


    if (!is_numeric($servings) || (int) $servings < 1) {
        return $this->json([
            'success' => false,
            'error' => "Le nombre de portions est invalide"
        ], 400);
    }

    if (isset($data['image']) && !$this->isValidImageUrl($data['image'])) {
        return $this->json([
            'success' => false,
            'error' => "Le champ 'image' doit être une URL http(s)"
        ], 400);
    }


        try {
            // Créer la recette
            $recipe = new Recipe();
            $recipe->setName($name);
            $recipe->setDescription($description);
            $recipe->setServings((int) $servings);
            $recipe->setIsDraft($isDraft);
            $recipe->setIsPublic($isDraft ? false : (bool) $data['is_public']);
            $recipe->setUser($user);
                

            // Gedmo Sluggable et Timestampable ne se déclenchent pas sur Scalingo
            // Le slug est toujours généré côté serveur : un client ne peut pas imposer ni "squatter" un slug
            $recipe->setSlug($this->buildSlug($name !== '' ? $name : 'brouillon'));
            $recipe->setCreatedAt(new \DateTime());
            $recipe->setUpdatedAt(new \DateTime());

            // Champs optionnels
            if (isset($data['duration'])) $recipe->setDuration((int) $data['duration']);
            if (isset($data['time'])) $recipe->setTime((int) $data['time']);
            if (isset($data['difficulty'])) $recipe->setDifficulty($data['difficulty']);
            if (isset($data['dish_type'])) $recipe->setDishType($data['dish_type']);
            if (isset($data['image'])) $recipe->setImage($data['image']);
            if (isset($data['steps']) && is_array($data['steps'])) $recipe->setSteps($data['steps']);

            // Ajouter les régimes alimentaires
            if (isset($data['diet_ids']) && is_array($data['diet_ids'])) {
                $diets = $this->em->getRepository(Diet::class)->findBy(['id' => $data['diet_ids']]);
                foreach ($diets as $diet) {
                    $recipe->addDietsHasRecipe($diet);
                }
            }

            // Ajouter les ingrédients
            if (isset($data['ingredients']) && is_array($data['ingredients'])) {
                foreach ($data['ingredients'] as $ingData) {
                    $ingredient = $this->em->getRepository(Ingredient::class)
                        ->find($ingData['ingredient_id'] ?? null);

                    if (!$ingredient) continue;

                    // Créer la relation RecipeIngredient
                    $recipeIngredient = new \App\Entity\RecipeIngredient();
                    $recipeIngredient->setRecipe($recipe);
                    $recipeIngredient->setIngredient($ingredient);
                    $recipeIngredient->setQuantity((float) ($ingData['quantity'] ?? 0));
                    
                    // Récupérer l'unité si fournie
                    if (isset($ingData['unit_id'])) {
                        $unit = $this->em->getRepository(Units::class)->find($ingData['unit_id']);
                        $recipeIngredient->setUnit($unit);
                    }

                    $recipe->addRecipeIngredient($recipeIngredient);
                    $this->em->persist($recipeIngredient);
                }
            }

            // Matching automatique des ingrédients depuis le texte IA
            // (uniquement quand aucun ingrédient explicite n'est fourni dans la requête)
            if (empty($data['ingredients']) && !empty($data['description'])) {
                $matches = $this->ingredientMatcher->matchFromText($data['description']);
                foreach ($matches as $match) {
                    if (!$match['ingredient']) {
                        continue;
                    }
                    $ri = new \App\Entity\RecipeIngredient();
                    $ri->setRecipe($recipe);
                    $ri->setIngredient($match['ingredient']);
                    $ri->setQuantity((int) round($match['quantity']));
                    $ri->setUnitLabel($match['unit'] ?: null);
                    $recipe->addRecipeIngredient($ri);
                    $this->em->persist($ri);
                }
            }

            // 💾 Sauvegarder la recette
            $this->em->persist($recipe);
            $this->em->flush();

            return $this->jsonWithUserId([
                'success' => true,
                'message' => 'Recette créée avec succès',
                'recipe' => $this->recipeService->serializeRecipe($recipe, $user)
            ], 201);

        } catch (\Exception $e) {
            $this->logger->error('Création de recette impossible', ['exception' => $e]);
            return $this->json([
                'success' => false,
                'error' => 'Impossible de créer la recette'
            ], 500);
        }
    }

    /**
     * POST /admin/recipes/generate
     * Générer une recette via l'IA
     */
    #[Route('/generate', name: 'generate', methods: ['POST'])]
    public function generate(
        Request $request, 
        \App\Service\AiRecipeService $aiService, 
        \App\Service\CsrfService $csrfService
    ): Response {
        
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $csrfToken = $request->headers->get('X-CSRF-TOKEN');
        if (!$csrfService->isValid('api', $csrfToken)) {
            return $this->json(['error' => 'Invalid CSRF token'], 403);
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Non authentifié'], 401);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        if (empty($data['ingredient_search']) && empty($data['ingredients_selected'])) {
            return $this->json([
                'success' => false,
                'error' => 'Veuillez fournir au moins un ingrédient.'
            ], 400);
        }

        try {
            $result = $aiService->generateRecipe($data);
            return $this->jsonWithUserId($result, 200);

        } catch (\Exception $e) {
            $this->logger->error('Génération de recette IA impossible', ['exception' => $e]);
            return $this->json([
                'success' => false,
                'error' => 'Le générateur de recettes est indisponible'
            ], 502);
        }
    }

    /**
     * GET /admin/recipes/user/blacklist
     * Récupérer la liste noire des ingrédients de l'utilisateur
     */
    #[Route('/user/blacklist', name: 'user_blacklist', methods: ['GET'])]
    public function getUserBlacklist(Request $request): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }
        $blacklist = $user->getUserIngredientsBlacklist();

        $data = array_map(fn($ingredient) => [
            'id' => $ingredient->getId(),
            'name' => $ingredient->getName(),
            'slug' => $ingredient->getSlug()
        ], $blacklist->toArray());

        return $this->jsonWithUserId($data);
    }

    /**
     * GET /admin/recipes/favorites
     * Récupérer les recettes favorites de l'utilisateur
     */
    #[Route('/favorites', name: 'favorites', methods: ['GET'])]
    public function getFavorites(Request $request): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }
        $favorites = $user->getUserRecipePreferences();

        $data = array_map(fn(Recipe $r) => $this->recipeService->serializeRecipe($r, $user), $favorites->toArray());

        return $this->jsonWithUserId($data);
    }

    /**
     * POST /admin/recipes/user/data/send
     * Envoyer les données de l'utilisateur (RGPD)
     */
    #[Route('/user/data/send', name: 'send_user_data', methods: ['POST'])]
    public function sendUserData(Request $request): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        $userData = $this->userDataService->getUserData($user);
        $result = $this->dataService->sendUserData($userData, $user->getId());

        if ($result['success']) {
            return $this->json([
                'message' => 'Données utilisateur envoyées avec succès',
                'status_code' => $result['status_code'],
                'response' => $result['data'] ?? null
            ], 200);
        } else {
            return $this->json([
                'error' => 'Erreur lors de l\'envoi des données',
            ], 502);
        }
    }

    /**
     * GET /admin/recipes/trending
     * Récupérer les recettes tendances sur les 7 derniers jours.
     */
    #[Route('/trending', name: 'trending', methods: ['GET'])]
    public function trending(Request $request, RecipeRepository $recipeRepository): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        $since = new \DateTimeImmutable('-7 days');
        $recipes = $recipeRepository->findTrendingRecipesSince($since);

        $data = array_map(
            fn(Recipe $recipe) => $this->recipeService->serializeRecipeMinimal($recipe),
            $recipes
        );

        return $this->jsonWithUserId([
            'window' => [
                'days' => 7,
                'since' => $since->format(\DateTimeInterface::ATOM),
            ],
            'recipes' => $data,
            'total_results' => count($data),
        ]);
    }

    // ============= ROUTES GÉNÉRIQUES (APRÈS {id}) =============
    // Ces routes DOIVENT être après les routes spécifiques!

    /**
     * GET /admin/recipes/{id}
     * Obtenir les détails complets d'une recette
     */
    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(Request $request, Recipe $recipe): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->isVisible($recipe)) {
            return $this->notFound();
        }

        return $this->json($this->recipeService->serializeRecipe($recipe, $user), 200);
    }

    /**
     * PATCH /admin/recipes/{id}/edit
     * Modifier une recette existante
     * Body: { name?, description?, servings?, difficulty?, time?, duration?, dish_type?, image?, is_public?, diet_ids?, ingredients? }
     */
    #[Route('/{id}/edit', name: 'edit', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, Recipe $recipe, EntityManagerInterface $em): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        // Vérifier que l'utilisateur est l'auteur
        if ($recipe->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Non autorisé'], 403);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'JSON invalide'], 400);
        }
        if (isset($data['image']) && !$this->isValidImageUrl($data['image'])) {
            return $this->json(['error' => "Le champ 'image' doit être une URL http(s)"], 400);
        }

        $isDraft = $data['is_draft'] ?? $recipe->isDraft();

        if (!is_bool($isDraft)) {
            return $this->json([
                'error' => "Le champ 'is_draft' doit être un booléen"
            ], 400);
        }

        $name = $data['name'] ?? $recipe->getName();

        if (
            !is_string($name) ||
            mb_strlen($name) > 255 ||
            (!$isDraft && trim($name) === '')
        ) {
            return $this->json([
                'error' => "Le champ 'name' est invalide"
            ], 400);
        }

        // Mettre à jour les champs fournis
        if (isset($data['name'])) $recipe->setName($data['name']);
        if (isset($data['description'])) $recipe->setDescription($data['description']);
        if (isset($data['servings'])) $recipe->setServings((int) $data['servings']);
        if (isset($data['duration'])) $recipe->setDuration((int) $data['duration']);
        if (isset($data['time'])) $recipe->setTime((int) $data['time']);
        if (isset($data['difficulty'])) $recipe->setDifficulty($data['difficulty']);
        if (isset($data['dish_type'])) $recipe->setDishType($data['dish_type']);
        if (isset($data['image'])) $recipe->setImage($data['image']);
        
        $recipe->setIsDraft($isDraft);

        // Un brouillon ne peut jamais être public.
        if ($isDraft) {
            $recipe->setIsPublic(false);
        } elseif (array_key_exists('is_public', $data)) {
            $recipe->setIsPublic((bool) $data['is_public']);
        }

        if (isset($data['steps']) && is_array($data['steps'])) $recipe->setSteps($data['steps']);

        // Modifier les régimes
        if (isset($data['diet_ids'])) {
            foreach ($recipe->getDietsHasRecipe() as $diet) {
                $recipe->removeDietsHasRecipe($diet);
            }
            $diets = $em->getRepository(Diet::class)->findBy(['id' => $data['diet_ids']]);
            foreach ($diets as $diet) {
                $recipe->addDietsHasRecipe($diet);
            }
        }

        // Modifier les ingrédients
        if (isset($data['ingredients'])) {
            // Supprimer les anciens ingrédients
            foreach ($recipe->getRecipeIngredients() as $recipeIng) {
                $recipe->removeRecipeIngredient($recipeIng);
                $em->remove($recipeIng);
            }

            // Ajouter les nouveaux
            foreach ($data['ingredients'] as $ingData) {
                $ingredient = $em->getRepository(Ingredient::class)
                    ->find($ingData['ingredient_id'] ?? null);

                if (!$ingredient) continue;

                $recipeIngredient = new \App\Entity\RecipeIngredient();
                $recipeIngredient->setRecipe($recipe);
                $recipeIngredient->setIngredient($ingredient);
                $recipeIngredient->setQuantity((float) ($ingData['quantity'] ?? 0));
                
                // Récupérer l'unité si fournie
                if (isset($ingData['unit_id'])) {
                    $unit = $em->getRepository(Units::class)->find($ingData['unit_id']);
                    $recipeIngredient->setUnit($unit);
                }

                $recipe->addRecipeIngredient($recipeIngredient);
                $em->persist($recipeIngredient);
            }
        }

        $em->flush();

        return $this->jsonWithUserId($this->recipeService->serializeRecipe($recipe, $user), 200);
    }

    /**
     * DELETE /admin/recipes/{id}/delete
     * Supprimer une recette
     */
    #[Route('/{id}/delete', name: 'delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, Recipe $recipe, EntityManagerInterface $em): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        // Vérifier que l'utilisateur est l'auteur
        if ($recipe->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Non autorisé'], 403);
        }

        $em->remove($recipe);
        $em->flush();

        return $this->json(['message' => 'Recette supprimée avec succès'], 200);
    }

    /**
     * GET /admin/recipes/{id}/favorite/status
     * Vérifier si une recette est en favoris pour l'utilisateur courant
     */
    #[Route('/{id}/favorite/status', name: 'favorite_status', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function getFavoriteStatus(Request $request, Recipe $recipe): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->isVisible($recipe)) {
            return $this->notFound();
        }

        return $this->jsonWithUserId([
            'is_favorited' => $user->getUserRecipePreferences()->contains($recipe),
            'favorites_count' => $recipe->getUserRecipePreferences()->count()
        ], 200);
    }

    /**
     * POST /admin/recipes/{id}/favorite
     * Ajouter une recette aux favoris
     */
    #[Route('/{id}/favorite', name: 'add_favorite', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addToFavorites(Request $request, Recipe $recipe, EntityManagerInterface $em): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->isVisible($recipe)) {
            return $this->notFound();
        }

        // Vérifier que la recette n'est pas déjà en favoris
        if ($user->getUserRecipePreferences()->contains($recipe)) {
            return $this->json(['message' => 'La recette est déjà dans vos favoris'], 400);
        }

        $user->addUserRecipePreference($recipe);
        $em->flush();

        return $this->jsonWithUserId([
            'message' => 'Recette ajoutée aux favoris',
            'is_favorited' => true,
            'favorites_count' => $recipe->getUserRecipePreferences()->count()
        ], 200);
    }

    /**
     * DELETE /admin/recipes/{id}/favorite
     * Retirer une recette des favoris
     */
    #[Route('/{id}/favorite', name: 'remove_favorite', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function removeFromFavorites(Request $request, Recipe $recipe, EntityManagerInterface $em): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        // Vérifier que la recette est bien en favoris
        if (!$user->getUserRecipePreferences()->contains($recipe)) {
            return $this->json(['message' => 'La recette n\'est pas dans vos favoris'], 400);
        }

        $user->removeUserRecipePreference($recipe);
        $em->flush();

        return $this->jsonWithUserId([
            'message' => 'Recette supprimée des favoris',
            'is_favorited' => false,
            'favorites_count' => $recipe->getUserRecipePreferences()->count()
        ], 200);
    }

    #[Route('/count', name: 'count', methods: ['GET'])]
    public function count(Request $request, RecipeRepository $recipeRepository): Response
    {
        if ($err = $this->userManager->ensureAuthenticated($request)) {
            return $err;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur non authentifié'], Response::HTTP_UNAUTHORIZED);
        }

        $filters = [];

        if ($request->query->has('is_public')) {
            $filters['is_public'] = filter_var($request->query->get('is_public'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->query->has('difficulty')) {
            $filters['difficulty'] = $request->query->getString('difficulty');
        }

        if ($request->query->has('dish_type')) {
            $filters['dishType'] = $request->query->getString('dish_type');
        }

        // Compter uniquement les recettes de l'utilisateur courant
        if ($request->query->getBoolean('mine')) {
            $filters['mine'] = true;
        }

        // Ne compte que les recettes visibles : publiques + celles de l'utilisateur
        $count = $recipeRepository->countVisibleTo($user, $filters);

        return $this->jsonWithUserId([
            'count' => $count,
            'filters' => array_keys($filters)
        ]);
    }
}