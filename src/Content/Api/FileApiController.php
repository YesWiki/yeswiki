<?php

namespace YesWiki\Content\Api;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Content\Service\EntryCreation;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestedFiles;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Core\ApiResponse;
use YesWiki\Core\YesWikiController;
use YesWiki\Files\Service\ImageResizer;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\SignedTokens;

class FileApiController extends YesWikiController
{
    /** What an image opened on its own may do: draw itself, and run nothing. */
    private const SVG_POLICY = "; default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox";

    /** Ceiling on a `?width=`/`?height=`: they name a file on disk and arrive in a URL. */
    private const MAX_RESIZE = 4000;

    /** The format every resized copy is written in, whatever the original was. */
    private const DERIVED_FORMAT = 'webp';

    /**
     * Consolidated upload route (ticket 17, replaces tools/attach's legacy upload.php page-handler AND the AJAX qqFileUploader path -- both funneled into the same underlying attach code already, this is the one real validated path they become).
     */
    #[Route('/api/files', methods: ['POST'], options: ['acl' => ['public']])]
    public function uploadFile(Request $request): ApiResponse
    {
        $pageTag = (string)$request->request->get('pageTag', '');
        if (empty($pageTag)) {
            return new ApiResponse(['error' => "'pageTag' should not be empty"], Response::HTTP_BAD_REQUEST);
        }
        $waitsFor = $request->request->getString('suggesting');
        $suggesting = $waitsFor !== '';
        $forAForm = SuggestedFiles::isForAForm(['on' => $waitsFor]);
        if ($suggesting ? !($forAForm ? $this->mayProposeTo($waitsFor) : $this->getService(Suggestions::class)->mayAttachTo($pageTag)) : !$this->mayUploadFrom($pageTag, (string)$request->request->get('uploadToken', ''))) {
            throw new AccessDeniedHttpException();
        }

        $uploadedFile = $request->files->get('upFile');
        if (empty($uploadedFile)) {
            return new ApiResponse(['error' => _t('ERROR_NO_FILE_UPLOADED')], Response::HTTP_BAD_REQUEST);
        }

        $fileManager = $this->getService(FileManager::class);
        try {
            $stored = $fileManager->storeUpload($uploadedFile);
        } catch (\InvalidArgumentException $e) {
            return new ApiResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $entry = $fileManager->create(
            $stored['original_filename'],
            $stored['stored_filename'],
            $pageTag,
            $stored['size'],
            $stored['mime_type'],
            $suggesting ? SuggestedFiles::CLOSED : null,
        );
        if ($suggesting) {
            $this->getService(SuggestedFiles::class)->hold((string)$entry['tag'], $forAForm ? $waitsFor : $pageTag, $this->getService(AuthenticationService::class)->getLoggedUserName());
        }

        return new ApiResponse($this->withDerivedAttributes($entry), Response::HTTP_CREATED);
    }

    /** The id a page's file and image fields sign so that visitors who may not write it can still upload from its form. */
    public static function uploadTokenId(string $pageTag): string
    {
        return "POST api/files $pageTag";
    }

    /** Whether the requester fills a proposed entry of the form these files wait for, new or already sent. */
    private function mayProposeTo(string $fileHolder): bool
    {
        $formId = substr($fileHolder, strlen(SuggestedFiles::FORM_PREFIX));
        $form = $this->getService(FormManager::class)->getOne($formId);

        return !empty($form) && ($this->getService(EntryCreation::class)->mayPropose($form)
            || in_array((string)$form['id'], array_column($this->getService(ProposedEntries::class)->mine(), 'form'), true));
    }

    /** Whether the requester may edit the page, or reads it and holds the token its form was rendered with. */
    private function mayUploadFrom(string $pageTag, string $uploadToken): bool
    {
        $aclService = $this->getService(AclService::class);
        if ($aclService->mayEditContent($pageTag)) {
            return true;
        }

        return $aclService->hasAccess('read', $pageTag)
            && $this->getService(SignedTokens::class)->verify(self::uploadTokenId($pageTag), $uploadToken);
    }

    /**
     * A file entry as this API hands it out: its stored body, plus the extension and the family that follow from it.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function withDerivedAttributes(array $entry): array
    {
        $filename = (string)($entry['original_filename'] ?? '');
        $entry['extension'] = FileManager::extensionOf($filename);
        $entry['family'] = FileManager::familyOf((string)($entry['mime_type'] ?? ''), $filename);

        return $entry;
    }

    /** Sends a stored file to whoever may read it, never as a page of the wiki; a browser keeps it but asks each time, so that it follows the rights. */
    #[Route('/api/files/{tag}/download', methods: ['GET'], options: ['acl' => ['public']])]
    public function downloadFile(Request $request, string $tag): Response
    {
        $suggested = $this->getService(SuggestedFiles::class)->waiting($tag);
        if ($suggested === null) {
            $this->denyAccessUnlessGranted('read', $tag);
        } elseif (!$this->getService(SuggestedFiles::isForAForm($suggested) ? ProposedEntries::class : Suggestions::class)->maySeeFile($tag, $suggested)) {
            throw new AccessDeniedHttpException();
        }

        $fileManager = $this->getService(FileManager::class);
        $entry = $fileManager->getOne($tag);
        $path = $fileManager->getPhysicalPath($tag);
        if (empty($entry) || empty($path)) {
            return new ApiResponse(['error' => _t('ATTACH_PARAM_FILE_NOT_FOUND')], Response::HTTP_NOT_FOUND);
        }

        $filename = $entry['original_filename'] ?? basename($path);

        $mimeType = FileManager::servedMimeType((string)($entry['mime_type'] ?? ''));
        $resized = $this->resizedCopy($request, $path);
        if ($resized !== null) {
            $path = $resized;
            $mimeType = 'image/' . self::DERIVED_FORMAT;
            $filename = pathinfo($filename, PATHINFO_FILENAME) . '.' . self::DERIVED_FORMAT;
        }

        $disposition = !empty($request->query->get('download')) ? 'attachment' : 'inline';

        $storage = $this->getService(Storage::class);

        header_remove('X-Frame-Options');
        header_remove('Content-Security-Policy');

        $response = new StreamedResponse(
            function () use ($path, $storage) {
                $bytes = $storage->readStream($path);
                fpassthru($bytes);
                fclose($bytes);
            },
            Response::HTTP_OK,
            [
                'Content-Type' => $mimeType,
                'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
                'Content-Length' => (string)$storage->fileSize($path),
                'Cache-Control' => 'private, no-cache',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "frame-ancestors 'self'" . ($mimeType === 'image/svg+xml' ? self::SVG_POLICY : ''),
                'X-Frame-Options' => 'SAMEORIGIN',
            ]
        );
        $response->setEtag(sha1($path . json_encode($entry)));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * The WebP copy this request asked for, generated on first use, or null when it asked for none or the file is not a raster image.
     */
    private function resizedCopy(Request $request, string $path): ?string
    {
        $width = (int)$request->query->get('width', 0);
        $height = (int)$request->query->get('height', 0);
        $storage = $this->getService(Storage::class);
        $size = $storage->imageSize($path);
        if ($width < 1 || $height < 1 || $size === false) {
            return null;
        }
        if (!in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        $width = min($width, self::MAX_RESIZE);
        $height = min($height, self::MAX_RESIZE);
        $mode = $request->query->get('mode') === 'crop' ? 'crop' : 'fit';

        if ($mode === 'fit') {
            $width = min($width, $size[0]);
            $height = min($height, $size[1]);
        }

        $destination = FileManager::STORAGE_DIR . '/cache/' . pathinfo($path, PATHINFO_FILENAME)
            . "_{$mode}_{$width}_{$height}." . self::DERIVED_FORMAT;

        if ($storage->fileExists($destination)) {
            return $destination;
        }

        return $this->getService(ImageResizer::class)->resize($path, $destination, $width, $height, $mode) === $destination
            ? $destination
            : null;
    }

    /** List file entries the requester can read, for the file-picker UI (ticket 17). */
    #[Route('/api/files', methods: ['GET'], options: ['acl' => ['public']])]
    public function getFiles(Request $request): ApiResponse
    {
        $search = strtolower((string)$request->query->get('search', ''));
        $family = (string)$request->query->get('family', '');
        $fileManager = $this->getService(FileManager::class);
        $aclService = $this->getService(AclService::class);

        $entries = [];
        $suggested = $this->getService(SuggestedFiles::class)->all();
        foreach ($fileManager->getAllFileTags() as $tag) {
            if (isset($suggested[$tag]) || !$aclService->hasAccess('read', $tag)) {
                continue;
            }
            $entry = $fileManager->getReadable($tag);
            if (empty($entry)) {
                continue;
            }

            $entry = $this->withDerivedAttributes($entry);
            if (!empty($family) && $entry['family'] !== $family) {
                continue;
            }

            if (!empty($search)
                && !str_contains(strtolower((string)($entry['original_filename'] ?? '')), $search)
                && !str_contains($entry['extension'], $search)) {
                continue;
            }
            $entries[] = $entry;
        }

        return new ApiResponse(array_reverse($entries), Response::HTTP_OK);
    }
}
