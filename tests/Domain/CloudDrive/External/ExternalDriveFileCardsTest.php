<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;

/**
 * The file cards of a connected drive's references (`external/<id>`), as the `DriveFiles` card of a conversation
 * reads them: under the viewer's reach — in the conversation's agent space when the card names one —, unreadable items
 * left out like unknown ids, the facts the client knows, the place, the provider's open link, no content URL.
 */
class ExternalDriveFileCardsTest extends ExternalDriveAdminTestCase
{
    public function testAMemberGetsTheCardsOfTheReleasedFoldersInTheOrderAsked(): void
    {
        $notesReference = $this->referenceOf(self::SPACE_REPORTS, 'file-notes');
        $teamBReference = $this->referenceOf(self::SPACE_TEAM_B, 'file-b');

        $driveFileCards = $this->externalDriveAdminService->findFileCards([$teamBReference, 'drive/5', $notesReference, $teamBReference], self::MEMBER_ACCOUNT_ID);

        self::assertSame([$teamBReference, $notesReference], $this->referencesOf($driveFileCards), 'as asked, each once; a reference of our drive is not answered here');
        $notesCard = $driveFileCards->getElements()[1];
        self::assertSame('Notes.txt', $notesCard->name);
        self::assertSame(self::SPACE_REPORTS, $notesCard->driveSpaceId);
        self::assertSame('text/plain', $notesCard->contentType);
        self::assertFalse($notesCard->isFolder);
        self::assertSame('Team drive · Reports', $notesCard->placeLabel);
        self::assertSame('Google Drive', $notesCard->providerName);
        self::assertNull($notesCard->inlineUrl, 'no content URL: the bytes go through the content route');
        self::assertNull($notesCard->downloadUrl);
        self::assertNull($notesCard->thumbnailUrl);
    }

    public function testTheConversationsAgentSpaceDecidesWhichReleaseCounts(): void
    {
        $notesReference = $this->referenceOf(self::SPACE_REPORTS, 'file-notes');
        $teamBReference = $this->referenceOf(self::SPACE_TEAM_B, 'file-b');
        $references = [$notesReference, $teamBReference];

        self::assertSame([$notesReference], $this->referencesOf($this->externalDriveAdminService->findFileCards($references, self::MEMBER_ACCOUNT_ID, 13)), 'space 13 holds Reports only');
        self::assertSame([$teamBReference], $this->referencesOf($this->externalDriveAdminService->findFileCards($references, self::MEMBER_ACCOUNT_ID, 14)), 'space 14 holds Team B only');
        self::assertSame([], $this->referencesOf($this->externalDriveAdminService->findFileCards($references, self::MEMBER_ACCOUNT_ID, 99)), 'a space the account is no member of reaches nothing');
        self::assertSame([], $this->referencesOf($this->externalDriveAdminService->findFileCards($references, self::STRANGER_ACCOUNT_ID)), 'a stranger reaches nothing');
        self::assertSame($references, $this->referencesOf($this->externalDriveAdminService->findFileCards($references, self::OWNER_ACCOUNT_ID, 13)), 'the owner reaches its own connection');
    }

    public function testUnknownMalformedAndOutsideReferencesAreLeftOut(): void
    {
        $notesReference = $this->referenceOf(self::SPACE_REPORTS, 'file-notes');
        $this->worldItemsById['file-notes']['parents'] = ['outside'];
        $this->seedWorldItems();

        $driveFileCards = $this->externalDriveAdminService->findFileCards([$notesReference, 'external/999999', 'external/0', 'external/../1', 'external/12abc'], self::MEMBER_ACCOUNT_ID);

        self::assertSame([], $this->referencesOf($driveFileCards), 'an item that left the released folders is left out like an unknown id');
    }

    public function testAForeignNameIsEscapedAndOnlyAPlainHttpsLinkIsKept(): void
    {
        $this->worldItemsById['file-spoofed'] = ['id' => 'file-spoofed', 'name' => "Invoice\u{202E}fdp.exe", 'mimeType' => 'text/plain', 'parents' => ['root-a'], 'headRevisionId' => '1', 'content' => 'x', 'capabilities' => ['canEdit' => true, 'canComment' => true, 'canShare' => true, 'canTrash' => true]];
        $this->seedWorldItems();
        $spoofedReference = $this->referenceOf(self::SPACE_REPORTS, 'file-spoofed');

        $driveFileCard = $this->externalDriveAdminService->findFileCards([$spoofedReference], self::MEMBER_ACCOUNT_ID)->first();

        self::assertInstanceOf(DriveFileCard::class, $driveFileCard);
        self::assertSame('Invoice<U+202E>fdp.exe', $driveFileCard->name);
        self::assertSame('https://drive.example/file/d/1/view?usp=drivesdk', ExternalDriveAdminService::findSafeProviderOpenLink(' https://drive.example/file/d/1/view?usp=drivesdk '));
        foreach (['http://drive.example/x', 'javascript:alert(1)', 'https://user:pass@drive.example/x', "https://drive.example/a b", "https://drive.example/\u{202E}", '//drive.example/x', '/admin/drive', '', null] as $refusedLink) {
            self::assertNull(ExternalDriveAdminService::findSafeProviderOpenLink($refusedLink), (string)$refusedLink);
        }
    }

    public function testCardSetsAreMergedInTheOrderOfTheReferences(): void
    {
        $driveCards = new DriveFileCards();
        $driveCard = $this->card('drive/2');
        $driveCards->add($driveCard);
        $externalCards = new DriveFileCards();
        $externalCard = $this->card('external/7');
        $externalCards->add($externalCard);

        $merged = DriveFileCards::fromCardSetsInOrderOfReferences(['external/7', 'drive/9', 'drive/2', 'external/7'], $driveCards, null, $externalCards);

        self::assertSame(['external/7', 'drive/2'], $this->referencesOf($merged));
    }

    /** The reference of a provider item after the space's root (and the folder holding it) was listed */
    protected function referenceOf(int $driveSpaceId, string $providerItemId): string
    {
        $this->listRoot($driveSpaceId, self::OWNER_ACCOUNT_ID);
        return $this->mirrorItem($driveSpaceId, $providerItemId)->buildReference();
    }

    /** @return string[] */
    protected function referencesOf(DriveFileCards $driveFileCards): array
    {
        return array_values(array_map(static fn (DriveFileCard $driveFileCard): string => $driveFileCard->reference, $driveFileCards->getElements()));
    }

    protected function card(string $reference): DriveFileCard
    {
        $driveFileCard = new DriveFileCard();
        $driveFileCard->reference = $reference;
        return $driveFileCard;
    }
}
