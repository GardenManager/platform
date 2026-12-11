<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Problem;

/**
 * The codes of the Symfony Validator constraints that a violation of a service API can carry, for the client to tell
 * the rule a value broke without reading the English message. Any other code, such as one of an own constraint of a
 * service, has no case.
 */
enum ConstraintCode: string
{
    case IsBlank = 'c1051bb4-d103-4f74-8988-acbcafc7fdc3';
    case IsNull = 'ad32d13f-c3d4-423b-909a-857b961eb720';
    case TooShort = '9ff3fdc4-b214-49db-8718-39c315e33d45';
    case TooLong = 'd94b19cc-114f-4f44-9cc4-4138e80a87b9';
    case WrongLength = '4b6f5c76-22b4-409d-af16-fbe823ba9332';
    case InvalidEmail = 'bd79c0ab-ddba-46cc-a703-a7a4b08de310';
    case NoSuchChoice = '8e179f1b-97aa-4560-a02f-2a8b42e49df7';
    case TooFewChoices = '11edd7eb-5872-4b6e-9f12-89923999fd0e';
    case TooManyChoices = '9bd98e49-211c-433f-8630-fd1c2d0f08c3';
    case NotInRange = '04b91c99-a946-4221-afc5-e65ebac401eb';
    case AboveRange = '2d28afcb-e32e-45fb-a815-01c431a86a69';
    case BelowRange = '76454e69-502c-46c5-9643-f447d837c4d5';
    case NotGreaterThan = '778b7ae0-84d3-481a-9dec-35fdb64b1d78';
    case NotGreaterThanOrEqual = 'ea4e51d1-3342-48bd-87f1-9e672cd90cad';
    case NotLessThan = '079d7420-2d13-460c-8756-de810eeb37d2';
    case NotLessThanOrEqual = '30fbb013-d015-4232-8b3b-8f3be97a7e14';
    case InvalidDateFormat = '69819696-02ac-4a99-9ff0-14e127c4d1bc';
    case InvalidDate = '3c184ce5-b31d-4de7-8b76-326da7b2be93';
    case InvalidDateTimeFormat = '1a9da513-2640-4f84-9b6a-4d99dcddc628';
    case InvalidDateTime = 'd52afa47-620d-4d99-9f08-f4d85b36e33c';
    case InvalidTime = '5e797c9d-74f7-4098-baa3-94390c447b27';
    case InvalidType = 'ba785a8c-82cb-4283-967c-3cf342181b40';
    case NoRegexMatch = 'de1e3db3-5ed4-4941-aae4-59f3667cc3a3';
    case InvalidUrl = '57c2f299-1154-4870-89bb-ef3b1f5ad229';
}
