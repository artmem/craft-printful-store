<?php

namespace artmem\printfulstore\controllers;

use artmem\printfulstore\PrintfulStore;
use artmem\printfulstore\services\Mockups;
use Craft;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Serves a resized Printful mockup the first time it's requested; the file is
 * saved in the webroot, so later requests never reach Craft.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class MockupsController extends Controller
{
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['serve'];

    // Public Methods
    // =========================================================================

    /**
     * @param string $file e.g. `ab17…_preview-480.webp`
     * @return Response
     * @throws NotFoundHttpException if the file name isn't an allowed mockup
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionServe(string $file): Response
    {
        if (!preg_match('/^(' . Mockups::NAME_PATTERN . ')-(\d+)\.(webp|jpg)$/', $file, $matches)) {
            throw new NotFoundHttpException();
        }

        try {
            $path = PrintfulStore::getInstance()->getMockups()->generate($matches[1], (int)$matches[2], $matches[3]);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        } catch (\Throwable $e) {
            // Printful's CDN occasionally drops a request: show the original
            // rather than a broken image, and try again on the next request.
            Craft::warning('Mockup failed, redirecting to the original: ' . $e->getMessage(), __METHOD__);
            $this->response->getHeaders()->set('Cache-Control', 'no-store');
            return $this->redirect('https://files.cdn.printful.com/files/' . substr($matches[1], 0, 3) . "/{$matches[1]}.png", 302);
        }

        $response = $this->response;
        $response->getHeaders()->set('Cache-Control', 'public, max-age=31536000, immutable');

        return $response->sendFile($path, $file, [
            'mimeType' => $matches[3] === 'webp' ? 'image/webp' : 'image/jpeg',
            'inline' => true,
        ]);
    }
}
