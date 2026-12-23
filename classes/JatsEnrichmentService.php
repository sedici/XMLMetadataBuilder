<?php

/**
 * @file plugins/generic/XMLMetadataBuilder/classes/JatsEnrichmentService.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class JatsEnrichmentService
 *
 * @brief Enriquece el archivo JATS de una publicación (SUBMISSION_FILE_JATS) y lo
 *  mantiene al día entre versiones.
 *
 * El XML se reescribe en el mismo SubmissionFile (nueva revisión con
 * Repo::submissionFile()->edit), así el JATS de la publicación sigue siendo uno
 * solo y la versión anterior queda en el historial de revisiones del archivo.
 */

namespace APP\plugins\generic\XMLMetadataBuilder\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\Publication;
use PKP\config\Config;
use PKP\core\Core;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\security\Validation;
use PKP\submissionFile\SubmissionFile;
use Throwable;

class JatsEnrichmentService
{
    /** Log prefix */
    protected const LOG = '[XMLMetadataBuilder] ';

    /** Files being enriched in this request, to avoid re-entrant enrichment */
    protected static array $inProgress = [];

    /** Publications to enrich at the end of the request: [publicationId => reason] */
    protected static array $scheduled = [];

    /** Publications created as a new version in this request: [publicationId => true] */
    protected static array $versioning = [];

    /**
     * Remember that a publication is being created as a new version, so the
     * JATS that core copies to it is not taken for an upload: it is enriched
     * once the version is complete (Publication::version).
     */
    public static function markVersioning(int $publicationId): void
    {
        if ($publicationId) {
            self::$versioning[$publicationId] = true;
        }
    }

    /**
     * Whether a publication is being created as a new version in this request.
     */
    public static function isVersioning(int $publicationId): bool
    {
        return isset(self::$versioning[$publicationId]);
    }

    /**
     * Enrich a publication JATS at the end of the request.
     *
     * Publication::edit and Author::edit run before the changes are saved (and
     * author affiliations are saved inside the author update), so enriching
     * right away would use the old data. Several changes in the same request
     * (e.g. editing many authors) produce a single enrichment.
     * Core uses the same mechanism for its job queue and scheduler.
     */
    public static function scheduleEnrichment(int $publicationId, string $reason): void
    {
        if (!$publicationId) {
            return;
        }

        if (empty(self::$scheduled)) {
            $workingDir = getcwd();
            register_shutdown_function(static function () use ($workingDir) {
                // The working directory can change once the script has finished
                chdir($workingDir);
                (new static())->runScheduled();
            });
        }

        self::$scheduled[$publicationId] ??= $reason;
    }

    /**
     * Whether a file is being enriched right now (its new revision is being
     * written by this plugin), to ignore the SubmissionFile::edit it fires.
     */
    public static function isInProgress(int $submissionFileId): bool
    {
        return isset(self::$inProgress[$submissionFileId]);
    }

    /**
     * Enrich the publications scheduled during the request.
     */
    public function runScheduled(): void
    {
        $scheduled = self::$scheduled;
        self::$scheduled = [];

        foreach ($scheduled as $publicationId => $reason) {
            try {
                $publication = Repo::publication()->get($publicationId);
                if ($publication) {
                    $this->enrichPublication($publication, $reason);
                }
            } catch (Throwable $e) {
                error_log(self::LOG . "No se pudo enriquecer la publicación {$publicationId} ({$reason}): " . $e->getMessage());
            }
        }
    }

    /**
     * Whether a submission file is the JATS file of a publication.
     */
    public static function isPublicationJatsFile(SubmissionFile $submissionFile): bool
    {
        return (int) $submissionFile->getData('fileStage') === SubmissionFile::SUBMISSION_FILE_JATS
            && (int) $submissionFile->getData('assocType') === Application::ASSOC_TYPE_PUBLICATION;
    }

    /**
     * Get the JATS file stored for a publication, or null when the publication
     * only has the default content generated on the fly by core (jatsTemplate).
     */
    public function getPublicationJatsFile(Publication $publication): ?SubmissionFile
    {
        return Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$publication->getData('submissionId')])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_JATS])
            ->filterByAssoc(Application::ASSOC_TYPE_PUBLICATION, [$publication->getId()])
            ->getMany()
            ->first();
    }

    /**
     * Enrich the JATS file of a publication, if it has one.
     */
    public function enrichPublication(Publication $publication, string $reason): bool
    {
        $jatsFile = $this->getPublicationJatsFile($publication);
        if (!$jatsFile) {
            return false;
        }

        // Reload the publication so the enrichment sees the data as saved
        $publication = Repo::publication()->get($publication->getId()) ?? $publication;

        return $this->enrichJatsFile($jatsFile, $reason, $publication);
    }

    /**
     * Replace the <front> of a publication JATS file with the OJS metadata.
     *
     * Never throws: an enrichment error must not break the upload or the
     * publication. Errors are logged and the file is left untouched.
     *
     * @param string $reason upload|replace|edit|publish|version, used for logging
     *
     * @return bool Whether the file was rewritten
     */
    public function enrichJatsFile(SubmissionFile $jatsFile, string $reason, ?Publication $publication = null): bool
    {
        $fileId = $jatsFile->getId();
        if (isset(self::$inProgress[$fileId])) {
            return false;
        }
        self::$inProgress[$fileId] = true;

        try {
            $publication ??= Repo::publication()->get((int) $jatsFile->getData('assocId'));
            if (!$publication) {
                throw new \Exception('No se encontró la publicación ' . $jatsFile->getData('assocId'));
            }

            $submission = Repo::submission()->get((int) $jatsFile->getData('submissionId'));
            $context = app()->get('context')->get($submission->getData('contextId'));

            $originalXml = Repo::submissionFile()->getSubmissionFileContent($jatsFile);
            $enrichedXml = XMLMetadataProcessor::enrichFront($originalXml, $submission, $publication, $context, $fileId);

            if ($this->normalize($enrichedXml) === $this->normalize($originalXml)) {
                return false;
            }

            $this->replaceFileContent($jatsFile, $enrichedXml);
            $this->logEnrichment($jatsFile, $reason);

            return true;
        } catch (Throwable $e) {
            error_log(self::LOG . "No se pudo enriquecer el JATS {$fileId} ({$reason}): " . $e->getMessage());
            return false;
        } finally {
            unset(self::$inProgress[$fileId]);
        }
    }

    /**
     * Complete the copy of the JATS to a new version: copy the dependent files
     * (images) of the old publication JATS to the new one and enrich it, leaving
     * the "copied to the new version" entry in the activity log.
     *
     * Core copies the JATS file when a new version is created
     * (versionSubmissionFile) but not its dependent files. The copy is not
     * enriched when it is added (see markVersioning), but here, once the
     * version has its authors and metadata.
     */
    public function copyJatsToVersion(Publication $oldPublication, Publication $newPublication): void
    {
        unset(self::$versioning[$newPublication->getId()]);

        try {
            $oldJatsFile = $this->getPublicationJatsFile($oldPublication);
            $newJatsFile = $this->getPublicationJatsFile($newPublication);
            if (!$oldJatsFile || !$newJatsFile) {
                return;
            }

            // Do not duplicate them if they were already copied
            if ($this->getDependentFiles($newJatsFile)->isEmpty()) {
                foreach ($this->getDependentFiles($oldJatsFile) as $dependentFile) {
                    $this->copyDependentFile($dependentFile, $newJatsFile);
                }
            }

            if (!$this->enrichJatsFile($newJatsFile, 'version', $newPublication)) {
                // Already up to date: the copy is still worth recording
                $this->logEnrichment($newJatsFile, 'version');
            }
        } catch (Throwable $e) {
            error_log(self::LOG . 'No se pudo completar la copia del JATS a la publicación ' . $newPublication->getId() . ': ' . $e->getMessage());
        }
    }

    /**
     * Dependent files (images, etc.) of a submission file.
     */
    protected function getDependentFiles(SubmissionFile $parentFile): \Illuminate\Support\LazyCollection
    {
        return Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$parentFile->getData('submissionId')])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$parentFile->getId()])
            ->getMany();
    }

    /**
     * Copy a dependent file and attach it to another parent file.
     * Same approach as core's Repository::versionSubmissionFile().
     */
    protected function copyDependentFile(SubmissionFile $dependentFile, SubmissionFile $newParentFile): void
    {
        $fileService = app()->get('file');
        $oldFile = $fileService->get($dependentFile->getData('fileId'));
        $extension = pathinfo($oldFile->path, PATHINFO_EXTENSION);

        $newFileId = $fileService->add(
            Config::getVar('files', 'files_dir') . '/' . $oldFile->path,
            $this->getSubmissionDir($newParentFile) . '/' . uniqid() . ($extension ? '.' . $extension : '')
        );

        $newDependentFile = clone $dependentFile;
        $newDependentFile->setData('id', null);
        $newDependentFile->setData('fileId', $newFileId);
        $newDependentFile->setData('assocType', Application::ASSOC_TYPE_SUBMISSION_FILE);
        $newDependentFile->setData('assocId', $newParentFile->getId());

        Repo::submissionFile()->add($newDependentFile);
    }

    /**
     * Store new content for a submission file as a new revision of it.
     */
    protected function replaceFileContent(SubmissionFile $submissionFile, string $content): void
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'xmb_');
        try {
            file_put_contents($tempPath, $content);
            $newFileId = app()->get('file')->add(
                $tempPath,
                $this->getSubmissionDir($submissionFile) . '/' . uniqid() . '.xml'
            );
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }

        Repo::submissionFile()->edit($submissionFile, ['fileId' => $newFileId]);
    }

    protected function getSubmissionDir(SubmissionFile $submissionFile): string
    {
        $submission = Repo::submission()->get((int) $submissionFile->getData('submissionId'));

        return Repo::submissionFile()->getSubmissionDir($submission->getData('contextId'), $submission->getId());
    }

    /**
     * Leave a trace in the submission activity log.
     */
    protected function logEnrichment(SubmissionFile $jatsFile, string $reason): void
    {
        $logEntry = Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $jatsFile->getData('submissionId'),
            'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_METADATA_UPDATE,
            'userId' => Validation::loggedInAs() ?? Application::get()->getRequest()->getUser()?->getId(),
            'message' => 'plugins.generic.XMLMetadataBuilder.log.enriched.' . $reason,
            'isTranslated' => false,
            'dateLogged' => Core::getCurrentDate(),
        ]);
        Repo::eventLog()->add($logEntry);
    }

    /**
     * Normalize XML to compare documents ignoring formatting.
     */
    protected function normalize(string $xml): string
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!@$dom->loadXML($xml)) {
            return $xml;
        }
        return $dom->C14N() ?: $xml;
    }
}
