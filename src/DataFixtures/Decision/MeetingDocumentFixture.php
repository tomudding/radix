<?php

declare(strict_types=1);

namespace App\DataFixtures\Decision;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Decision\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Decision\Enums\MeetingDocumentTag;
use App\Entity\Decision\Meeting;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\MeetingDocumentCommentReaction;
use App\Entity\Decision\MeetingDocumentSeries;
use App\Entity\Decision\MeetingDocumentVersion;
use App\Entity\Decision\MeetingPoint;
use App\Entity\User\User;
use App\Service\Application\FileStorage;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;
use RuntimeException;

use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Documents on the complete GMM and the upcoming one: versioned documents under agenda points, one document that
 * migrated from the legacy flat model (no agenda point, no uploader, unknown upload date), and version history on
 * the agenda.
 */
class MeetingDocumentFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public function __construct(private readonly FileStorage $fileStorage)
    {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $uploader = $this->getReference(
            'user-8000',
            User::class,
        );

        // The agenda of the complete GMM was revised once; members see v1.1.
        $agenda = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-2',
            'Agenda',
            0,
        );
        $this->createVersion(
            $manager,
            $agenda,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-3 weeks'),
        );
        $this->createVersion(
            $manager,
            $agenda,
            'v1.1',
            $uploader,
            new DateTimeImmutable('-2 weeks'),
        );

        $decisionList = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-3',
            'Decision list',
            0,
        );
        $this->createVersion(
            $manager,
            $decisionList,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-2 weeks'),
        );

        // Migrated from the legacy flat model: no agenda point, no uploader, unknown upload date.
        $legacyDocument = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            null,
            'Letter to the GMM',
            0,
        );
        $this->createVersion(
            $manager,
            $legacyDocument,
            'v1',
            null,
            null,
        );

        $budget = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-7a',
            'Budget',
            0,
        );
        $budget->addTag(MeetingDocumentTag::Information);
        $budget->addTag(MeetingDocumentTag::Discussion);
        $this->createVersion(
            $manager,
            $budget,
            'v2.1',
            $uploader,
            new DateTimeImmutable('-1 week'),
        );

        $upcomingAgenda = $this->createDocument(
            $manager,
            'meeting-gmm-upcoming',
            'meeting-gmm-upcoming-point-2',
            'Agenda',
            0,
        );
        $upcomingAgenda->addTag(MeetingDocumentTag::Information);
        $upcomingAgenda->addTag(MeetingDocumentTag::Discussion);
        $this->createVersion(
            $manager,
            $upcomingAgenda,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-2 days'),
        );

        // The budget is added to the upcoming GMM for decision, with the same thread and the same file.
        $upcomingBudget = $this->createDocument(
            $manager,
            'meeting-gmm-upcoming',
            'meeting-gmm-upcoming-point-3',
            'Budget',
            0,
            $budget->series,
        );
        $upcomingBudget->addTag(MeetingDocumentTag::Decision);
        $upcomingBudget->setSourceDocument($budget);
        $this->createVersion(
            $manager,
            $upcomingBudget,
            'v2.1',
            $uploader,
            new DateTimeImmutable('-1 week'),
        );

        $this->seedDiscussion(
            $manager,
            $budget,
            $uploader,
        );
        // Additional documents for focus view demonstration
        $financialReport = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-2',
            'Financial report',
            0,
        );
        $this->createVersion(
            $manager,
            $financialReport,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-2 weeks'),
        );

        $activityReport = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-2',
            'Activity report',
            0,
        );
        $this->createVersion(
            $manager,
            $activityReport,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-2 weeks'),
        );

        $electionResults = $this->createDocument(
            $manager,
            'meeting-gmm-complete',
            'meeting-gmm-complete-point-2',
            'Election results',
            0,
        );
        $this->createVersion(
            $manager,
            $electionResults,
            'v1.0',
            $uploader,
            new DateTimeImmutable('-1 week'),
        );

        $manager->flush();
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            MeetingPointFixture::class,
            UserFixture::class,
        ];
    }

    private function createDocument(
        ObjectManager $manager,
        string $meetingReference,
        ?string $pointReference,
        string $name,
        int $position,
        ?MeetingDocumentSeries $series = null,
    ): MeetingDocument {
        if (null === $series) {
            $series = new MeetingDocumentSeries();
            $manager->persist($series);
        }

        $document = new MeetingDocument();
        $document->setSeries($series);
        $document->setMeeting($this->getReference(
            $meetingReference,
            Meeting::class,
        ));

        if (null !== $pointReference) {
            $document->point = $this->getReference(
                $pointReference,
                MeetingPoint::class,
            );
        }

        $document->name = $name;
        $document->displayPosition = $position;

        $manager->persist($document);

        return $document;
    }

    private function createVersion(
        ObjectManager $manager,
        MeetingDocument $document,
        string $label,
        ?User $uploader,
        ?DateTimeImmutable $uploadedAt,
    ): void {
        $version = new MeetingDocumentVersion();
        $version->setDocument($document);
        $version->versionLabel = $label;
        $version->path = $this->storePdf(
            sprintf(
                '%s %s',
                $document->name,
                $label,
            ),
            $document->meeting,
        );
        $version->uploadedBy = $uploader;
        $version->uploadedAt = $uploadedAt;

        $manager->persist($version);
        $manager->flush();
    }

    private function seedDiscussion(
        ObjectManager $manager,
        MeetingDocument $document,
        User $boardUser,
    ): void {
        $otherUser = $this->getReference(
            'user-8001',
            User::class,
        );

        $question = $this->createComment(
            $manager,
            $document,
            $otherUser,
            'How does this budget cover the planned committee activities?',
        );
        $answer = $this->createComment(
            $manager,
            $document,
            $boardUser,
            'The activity budget is on the following page; we can explain it at the meeting.',
            $question,
        );
        $removed = $this->createComment(
            $manager,
            $document,
            $otherUser,
            'This comment is kept as an example of a board removal.',
        );
        $removed->removeByBoard(
            $boardUser,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );

        $agree = new MeetingDocumentCommentReaction();
        $agree->member = $boardUser->member;
        $agree->type = MeetingDocumentCommentReactionType::Agree;
        $answer->addReaction($agree);
        $manager->persist($agree);

        $disagree = new MeetingDocumentCommentReaction();
        $disagree->member = $otherUser->member;
        $disagree->type = MeetingDocumentCommentReactionType::Disagree;
        $question->addReaction($disagree);
        $manager->persist($disagree);

        $manager->flush();
    }

    private function createComment(
        ObjectManager $manager,
        MeetingDocument $document,
        User $author,
        string $body,
        ?MeetingDocumentComment $parent = null,
    ): MeetingDocumentComment {
        $comment = new MeetingDocumentComment();
        $comment->setSeries($document->series);
        $comment->setAuthor($author->member);
        $comment->authorName = $author->getDisplayName();
        $comment->documentName = $document->name;
        $comment->body = $body;
        $comment->setPostedUnder($document);
        $comment->setParent($parent);

        $manager->persist($comment);

        return $comment;
    }

    /**
     * Store a tiny generated PDF, so downloads work against the storage backend without shipping binaries.
     */
    private function storePdf(
        string $marker,
        Meeting $meeting,
    ): string {
        $temporaryFile = tempnam(
            sys_get_temp_dir(),
            'fixture-pdf-',
        );

        if (false === $temporaryFile) {
            throw new RuntimeException('Could not create a temporary file for a fixture PDF.');
        }

        file_put_contents(
            $temporaryFile,
            sprintf(
                "%%PDF-1.4\n%% %s\n%%%%EOF\n",
                $marker,
            ),
        );

        try {
            return $this->fileStorage->store(
                StorageNamespace::MeetingDocument,
                $temporaryFile,
                $meeting->getStorageScope(),
            )->path;
        } finally {
            unlink($temporaryFile);
        }
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
