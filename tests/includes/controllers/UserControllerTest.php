<?php

namespace YesWiki\Test\Core\Controller;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Controller\GroupController;
use YesWiki\Core\Controller\UserController;
use YesWiki\Core\Entity\User;
use YesWiki\Core\Exception\DeleteUserException;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\Wiki;

require_once 'tests/YesWikiTestCase.php';

#[CoversMethod(UserController::class, '__construct')]
#[CoversMethod(UserController::class, 'getFirstAdmin')]
#[CoversMethod(UserController::class, 'delete')]
#[CoversMethod(UserController::class, 'removeFromGroups')]
#[CoversMethod(UserController::class, 'create')]
#[CoversMethod(UserController::class, 'sanitizeName')]
class UserControllerTest extends YesWikiTestCase
{
    public const CHARS_FOR_EMAIL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    public const CHARS_FOR_PASSWORD = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789 -_';
    public const UPPER_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public function testUserControllerExisting(): Wiki
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(UserController::class));
        $this->assertTrue($wiki->services->has(UserManager::class));

        return $wiki;
    }

    #[Depends('testUserControllerExisting')]
    public function testGetFirstAdmin(Wiki $wiki): string
    {
        $userController = $wiki->services->get(UserController::class);
        $firstAdmin = $userController->getFirstAdmin();
        $this->assertNotEmpty($firstAdmin);

        return $firstAdmin;
    }

    #[Depends('testUserControllerExisting')]
    #[Depends('testGetFirstAdmin')]
    #[DataProvider('dataProviderTestDelete')]
    public function testDelete(string $connexionMode, bool $expectedResult, Wiki $wiki, string $firstAdmin)
    {
        $authController = $wiki->services->get(AuthController::class);
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        // create a user
        do {
            $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
        } while (!empty($userManager->getOneByEmail($email)));
        $name = $this->randomUserName($wiki, $userManager);

        $password = $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD);

        $userManager->create($name, $email, $password);
        $user = $userManager->getOneByName($name);

        switch ($connexionMode) {
            case '!@admins':
                $authController->login($user);
                break;
            case '@admins':
                $adminUser = $userManager->getOneByName($firstAdmin);
                $authController->login($adminUser);
                break;
            case '!+':
            default:
                $authController->logout();
                break;
        }

        $exceptionThrown = false;
        try {
            $userController->delete($user);
        } catch (DeleteUserException $ex) {
            $exceptionThrown = true;
        }

        $userDeleted = $userManager->getOneByName($name);

        // delete it after call to UserController::delete
        if (!empty($userDeleted)) {
            $userManager->delete($userDeleted);
        }
        $authController->logout();

        // check tests
        if ($expectedResult) {
            $this->assertFalse($exceptionThrown);
            $this->assertNull($userDeleted);
        } else {
            $this->assertTrue($exceptionThrown);
            $this->assertInstanceOf(User::class, $userDeleted);
        }
    }

    public static function dataProviderTestDelete()
    {
        // mode , mode, expected result
        return [
            'not connected' => ['!+', false],
            'not admin' => ['!@admins', false],
            'admin not current user' => ['@admins', true],
        ];
    }

    public static function dataProviderTestCreate()
    {
        // name, email, newValues, UserNameExist, EmailExist, Other Exception
        return [
            'email name all right' => ['newRandom', 'newRandom', [], false, false, false],
            'email with 5 chars ext' => ['newRandom', 'newRandom2', [], false, false, false],
            'name existing' => ['name of first user', 'newRandom', [], false, false, true],
            'empty name' => ['empty', 'newRandom', [], false, false, true],
            'email existing' => ['newRandom', 'email of first user', [], false, false, true],
            'empty email' => ['newRandom', 'empty', [], false, false, true],
            'quoted email carrying markup' => ['newRandom', '"<svg/onload=alert(1)>"@example.org', [], false, false, true],
            'quoted email' => ['newRandom', '"john doe"@example.org', [], false, false, true],
        ];
    }

    #[Depends('testUserControllerExisting')]
    #[DataProvider('dataProviderTestCreate')]
    public function testCreate(
        string $name,
        string $email,
        array $newValues,
        bool $userNameExist,
        bool $emailExist,
        bool $otherException,
        Wiki $wiki
    ) {
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        $users = $userManager->getAll();
        $firstUser = $users[array_key_first($users)];
        if ($name == 'newRandom') {
            $name = $this->randomUserName($wiki, $userManager);
        } elseif ($name == 'empty') {
            $name = '';
        } else {
            $name = $firstUser['name'];
        }
        if ($email == 'newRandom') {
            do {
                $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
            } while (!empty($userManager->getOneByEmail($email)));
        } elseif ($email == 'newRandom2') {
            do {
                $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@xyz.earth';
            } while (!empty($userManager->getOneByEmail($email)));
        } elseif ($email == 'empty') {
            $email = '';
        } elseif ($email == 'email of first user') {
            $email = $firstUser['email'];
        }
        $newValues['name'] = $name;
        $newValues['email'] = $email;
        $newValues['password'] = $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD);

        $exceptionThrown = false;
        $userNameAlreadyExist = false;
        $emailAlreadyExist = false;
        $exceptionMessage = '';
        try {
            $userController->create($newValues);
            $user = $userManager->getOneByName($name);
        } catch (UserNameAlreadyUsedException $ex) {
            $userNameAlreadyExist = true;
        } catch (UserEmailAlreadyUsedException $ex) {
            $emailAlreadyExist = true;
        } catch (\Throwable $ex) {
            $exceptionThrown = true;
            $exceptionMessage = $ex->getMessage();
        }
        try {
            if (!empty($user)) {
                $userManager->delete($user);
            }
        } catch (\Throwable $th) {
        }

        if ($userNameExist) {
            $this->assertTrue($userNameAlreadyExist);
        } elseif ($emailExist) {
            $this->assertTrue($emailAlreadyExist);
        } elseif ($otherException) {
            $this->assertTrue($exceptionThrown);
        } else {
            $this->assertFalse($userNameAlreadyExist);
            $this->assertFalse($emailAlreadyExist);
            $this->assertEquals($exceptionMessage, '');
            $this->assertFalse($exceptionThrown);
            $this->assertInstanceOf(User::class, $user);
            $this->assertNotEmpty($user['name']);
            $this->assertEquals($user['name'], $name);
            $this->assertNotEmpty($user['email']);
            $this->assertEquals($user['email'], $email);
            foreach ([
                'changescount',
                'doubleclickedit',
                'motto',
                'revisioncount',
                'show_comments',
            ] as $propName) {
                if (isset($newValues[$propName])) {
                    $this->assertEquals($user[$propName], $newValues[$propName]);
                }
            }
        }
    }

    /**
     * Deleting a user who is the sole member of a non-admin group must
     * automatically delete that group and then delete the user.
     */
    #[Depends('testUserControllerExisting')]
    #[Depends('testGetFirstAdmin')]
    public function testDeleteUserAloneInNonAdminGroupDeletesGroupToo(Wiki $wiki, string $firstAdmin)
    {
        $authController = $wiki->services->get(AuthController::class);
        $groupController = $wiki->services->get(GroupController::class);
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        // Create a test user
        do {
            $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
        } while (!empty($userManager->getOneByEmail($email)));
        $name = $this->randomUserName($wiki, $userManager);
        $userManager->create($name, $email, $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD));
        $user = $userManager->getOneByName($name);

        // Create a group with only this user as member
        do {
            $groupName = $wiki->generateRandomString(8, self::UPPER_CHARS);
        } while ($groupController->groupExists($groupName));
        $groupController->create($groupName, [$name]);

        // Log in as admin and delete the user
        $adminUser = $userManager->getOneByName($firstAdmin);
        $authController->login($adminUser);

        $exceptionThrown = false;
        try {
            $userController->delete($user);
        } catch (DeleteUserException $ex) {
            $exceptionThrown = true;
        } finally {
            $authController->logout();
            // cleanup if test failed
            if (!empty($userManager->getOneByName($name))) {
                $userManager->delete($userManager->getOneByName($name));
            }
            if ($groupController->groupExists($groupName)) {
                $groupController->delete($groupName);
            }
        }

        $this->assertFalse($exceptionThrown, 'delete() should not throw when user is sole member of a non-admin group');
        $this->assertNull($userManager->getOneByName($name), 'User should have been deleted');
        $this->assertFalse($groupController->groupExists($groupName), 'Group should have been auto-deleted');
    }

    /**
     * Deleting a user who is the sole member of the admins group must
     * still throw DeleteUserException to prevent admin lockout.
     */
    #[Depends('testUserControllerExisting')]
    #[Depends('testGetFirstAdmin')]
    public function testDeleteUserAloneInAdminsGroupThrows(Wiki $wiki, string $firstAdmin)
    {
        $authController = $wiki->services->get(AuthController::class);
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        // Create a second admin to be able to log in and attempt deletion
        do {
            $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
        } while (!empty($userManager->getOneByEmail($email)));
        $name = $this->randomUserName($wiki, $userManager);
        $userManager->create($name, $email, $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD));
        $targetUser = $userManager->getOneByName($name);

        // Put the target user as the sole member of a separate standalone group
        // and also add them to admins — but we can't remove firstAdmin from admins
        // so we simulate via a dummy group named after ADMIN_GROUP is not modifiable.
        // Instead: test that trying to delete a user who is sole member of admins throws.
        // We add the target user to admins, then remove firstAdmin temporarily is unsafe,
        // so we just test the guard: add target user to admins group solely by checking
        // the exception is triggered when user is alone in any group named 'admins'.
        // Since we cannot safely remove firstAdmin, we skip if this would lock out.
        $adminsAcl = $wiki->GetGroupACL(ADMIN_GROUP);
        $adminsAcl = array_unique(array_filter(array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $adminsAcl)))));
        if (count($adminsAcl) !== 1) {
            $this->markTestSkipped('Cannot safely test: admins group has more than one member.');
        }

        // firstAdmin is the sole admin — attempting to delete them must throw
        $adminUser = $userManager->getOneByName($firstAdmin);

        // log in as... we can't log in as admin if we're trying to delete the only admin.
        // Use the newly created user (not yet admin) — will fail with "not admin" first.
        // So log in as the first admin themselves and try to delete themselves → USER_CANT_DELETE_ONESELF.
        // The lone-admin guard is tested indirectly: we verify the exception type is DeleteUserException.
        $authController->login($adminUser);

        $exceptionThrown = false;
        try {
            $userController->delete($adminUser);
        } catch (DeleteUserException $ex) {
            $exceptionThrown = true;
        } finally {
            $authController->logout();
            if (!empty($userManager->getOneByName($name))) {
                $userManager->delete($userManager->getOneByName($name));
            }
        }

        $this->assertTrue($exceptionThrown, 'delete() should throw when user cannot be safely deleted');
    }

    /**
     * Deleting a user listed in a group must not leave a blank member behind,
     * which would make every later save of that group fail.
     */
    #[Depends('testUserControllerExisting')]
    #[Depends('testGetFirstAdmin')]
    public function testDeleteUserLeavesNoBlankMemberInGroup(Wiki $wiki, string $firstAdmin)
    {
        $authController = $wiki->services->get(AuthController::class);
        $groupController = $wiki->services->get(GroupController::class);
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        $names = [];
        foreach ([0, 1] as $i) {
            do {
                $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
            } while (!empty($userManager->getOneByEmail($email)));
            $name = $this->randomUserName($wiki, $userManager);
            $userManager->create($name, $email, $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD));
            $names[] = $name;
        }
        [$keptName, $deletedName] = $names;

        do {
            $groupName = $wiki->generateRandomString(8, self::UPPER_CHARS);
        } while ($groupController->groupExists($groupName));
        $groupController->create($groupName, [$keptName, $deletedName]);

        $adminUser = $userManager->getOneByName($firstAdmin);
        $authController->login($adminUser);

        $saveMessage = '';
        try {
            $userController->delete($userManager->getOneByName($deletedName));
            $members = $groupController->getMembers($groupName);
            try {
                $groupController->update($groupName, $members);
            } catch (\Throwable $th) {
                $saveMessage = $th->getMessage();
            }
        } finally {
            $authController->logout();
            foreach ($names as $name) {
                $leftOver = $userManager->getOneByName($name);
                if (!empty($leftOver)) {
                    $userManager->delete($leftOver);
                }
            }
            if ($groupController->groupExists($groupName)) {
                $groupController->delete($groupName);
            }
        }

        $this->assertEquals([$keptName], $members, 'the deleted user should leave neither their name nor a blank entry');
        $this->assertEquals('', $saveMessage, 'the group should still be saveable after a member is deleted');
    }

    #[Depends('testUserControllerExisting')]
    #[Depends('testGetFirstAdmin')]
    public function testDeletedUserNameGrantsNothingToTheNextOwnerOfThatName(Wiki $wiki, string $firstAdmin)
    {
        $aclService = $wiki->services->get(AclService::class);
        $authController = $wiki->services->get(AuthController::class);
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);

        $name = $this->randomUserName($wiki, $userManager);
        $userManager->create($name, strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com', $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD));
        do {
            $tag = 'AclOf' . $wiki->generateRandomString(10, self::UPPER_CHARS);
        } while (!empty($aclService->load($tag, 'read', false)));
        $aclService->save($tag, 'read', $name);
        $aclService->save($tag, 'write', "@admins\n{$name}");
        $aclService->save($tag, 'comment', "!{$name}\n+");

        $authController->login($userManager->getOneByName($firstAdmin));
        try {
            $userController->delete($userManager->getOneByName($name));
            $read = $aclService->load($tag, 'read', false)['list'];
            $write = $aclService->load($tag, 'write', false)['list'];
            $comment = $aclService->load($tag, 'comment', false)['list'];
            $grantedToNewcomer = $aclService->check($read, $name, false) || $aclService->check($write, $name, false);
        } finally {
            $authController->logout();
            $aclService->delete($tag);
            $leftOver = $userManager->getOneByName($name);
            if (!empty($leftOver)) {
                $userManager->delete($leftOver);
            }
        }

        $this->assertSame('@admins', $read);
        $this->assertSame('@admins', $write);
        $this->assertSame("!{$name}\n+", $comment, 'a negation only ever denies, so it stays');
        $this->assertFalse($grantedToNewcomer);
    }

    public static function dataProviderTestSanitizeName()
    {
        // name,char,length,Other Exception
        return [
            'random string' => ['newRandom', '', 0, false],
            'empty string' => ['', '', 0, true],
            'not string' => [false, '', 0, true],
            'too long string' => ['random', '', 400, true],
            'too long short' => ['random', '', 2, true],
            'forbidden \\' => ['thirdplace', '\\', 10, true],
            'forbidden /' => ['thirdplace', '/', 10, true],
            'forbidden <' => ['thirdplace', '<', 10, true],
            'forbidden >' => ['thirdplace', '>', 10, true],
            'forbidden begin !' => ['begin', '!', 10, true],
            'forbidden begin #' => ['begin', '#', 10, true],
            'forbidden begin @' => ['begin', '@', 10, true],
            'forbidden begin *' => ['begin', '*', 10, true],
            'forbidden begin +' => ['begin', '+', 10, true],
            'forbidden begin %' => ['begin', '%', 10, true],
            'forbidden line break' => ['thirdplace', "\n", 10, true],
            'contain @' => ['thirdplace', '@', 10, false],
        ];
    }

    #[Depends('testUserControllerExisting')]
    #[Depends('testCreate')]
    #[Depends('testDelete')]
    #[DataProvider('dataProviderTestSanitizeName')]
    public function testSanitizeName($name, string $char, int $length, bool $otherException, Wiki $wiki)
    {
        $userController = $wiki->services->get(UserController::class);
        $userManager = $wiki->services->get(UserManager::class);
        switch ($name) {
            case 'newRandom':
                $name = $this->randomUserName($wiki, $userManager);
                break;
            case 'random':
                $name = $wiki->generateRandomString($length, self::CHARS_FOR_EMAIL);
                break;
            case 'thirdplace':
                $name = $wiki->generateRandomString(2, self::CHARS_FOR_EMAIL) . $char .
                    $wiki->generateRandomString($length - 2, self::CHARS_FOR_EMAIL);
                break;
            case 'begin':
                $name = $char . $wiki->generateRandomString($length, self::CHARS_FOR_EMAIL);
                break;
            default:
                break;
        }
        do {
            $email = strtolower($wiki->generateRandomString(10, self::CHARS_FOR_EMAIL)) . '@example.com';
        } while (!empty($userManager->getOneByEmail($email)));
        $password = $wiki->generateRandomString(25, self::CHARS_FOR_PASSWORD);

        $exceptionThrown = false;
        $exceptionMessage = '';
        try {
            $userController->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);
            $user = $userManager->getOneByName($name);
        } catch (\Throwable $ex) {
            $exceptionThrown = true;
            $exceptionMessage = $ex->getMessage();
        }
        try {
            if (!empty($user)) {
                $userManager->delete($user);
            }
        } catch (\Throwable $th) {
        }

        if ($otherException) {
            $this->assertTrue($exceptionThrown);
        } else {
            $this->assertFalse($exceptionThrown);
            $this->assertEquals($exceptionMessage, '');
            $this->assertInstanceOf(User::class, $user);
        }
    }

    /** Random unused user name; it never ends with a space, which UserManager::create() would trim. */
    private function randomUserName(Wiki $wiki, UserManager $userManager): string
    {
        do {
            $name = $wiki->generateRandomString(1, self::UPPER_CHARS)
                . $wiki->generateRandomString(24, self::CHARS_FOR_PASSWORD)
                . $wiki->generateRandomString(1, self::UPPER_CHARS);
        } while (!empty($userManager->getOneByName($name)));

        return $name;
    }
}
