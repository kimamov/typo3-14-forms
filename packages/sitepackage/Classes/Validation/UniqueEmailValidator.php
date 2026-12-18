<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Validation;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Validation\Validator\AbstractValidator;

/**
 * Example of a server-only validator: the email address must not belong to an
 * existing frontend user. It has no client equivalent, so the browser only
 * learns about it through server validation (on blur, in `client+server`
 * mode) or on submit.
 *
 * Form definition:
 *
 *   validators:
 *     - identifier: UniqueEmail
 *
 * Options:
 *   - pid: limit the lookup to frontend users stored on this page (default: all)
 */
final class UniqueEmailValidator extends AbstractValidator
{
    protected $supportedOptions = [
        'pid' => [0, 'Only check frontend users stored on this page; 0 checks all', 'integer'],
    ];

    protected function isValid(mixed $value): void
    {
        if (!is_string($value) || trim($value) === '') {
            return;
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('fe_users');
        $queryBuilder
            ->count('uid')
            ->from('fe_users')
            ->where($queryBuilder->expr()->eq(
                'email',
                $queryBuilder->createNamedParameter(trim($value)),
            ));

        $pid = (int)$this->options['pid'];
        if ($pid > 0) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)));
        }

        if ((int)$queryBuilder->executeQuery()->fetchOne() > 0) {
            // Translate or reword it per form with validationErrorMessages (code 1766000100).
            $this->addError('This email address is already registered.', 1766000100);
        }
    }
}
