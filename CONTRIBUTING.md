# Contributing to Symfony Firestore Cache Adapter

First off, thank you for considering contributing to this project! It's people like you that make this adapter a great tool for the Symfony community.

## Code of Conduct

This project and everyone participating in it is governed by our [Code of Conduct](CODE_OF_CONDUCT.md). By participating, you are expected to uphold this code.

## How Can I Contribute?

### Reporting Bugs

Before creating bug reports, please check the existing issues as you might find out that you don't need to create one. When you are creating a bug report, please include as many details as possible:

- **Use a clear and descriptive title**
- **Describe the exact steps to reproduce the problem**
- **Provide specific examples** - Include code snippets, error messages, or screenshots
- **Describe the behavior you observed** and what you expected to see
- **Include your environment details**: PHP version, Symfony version, Firestore SDK version

### Suggesting Enhancements

Enhancement suggestions are tracked as GitHub issues. When creating an enhancement suggestion, please include:

- **Use a clear and descriptive title**
- **Provide a detailed description** of the suggested enhancement
- **Explain why this enhancement would be useful** to most users
- **List any similar features** in other cache adapters

### Pull Requests

1. **Fork the repository** and create your branch from `main`
2. **Install dependencies**: `composer install`
3. **Make your changes**
4. **Add tests** for any new functionality
5. **Ensure tests pass**: `composer test`
6. **Run static analysis**: `composer phpstan`
7. **Fix code style**: `composer cs:fix`
8. **Update documentation** if needed
9. **Commit your changes** using descriptive commit messages
10. **Push to your fork** and submit a pull request

## Development Setup

### Prerequisites

- PHP 8.2 or higher
- Composer
- Docker (for Firestore Emulator)

### Installation

```bash
# Clone your fork
git clone https://github.com/YOUR-USERNAME/symfony-firestore-cache-adapter.git
cd symfony-firestore-cache-adapter

# Install dependencies
composer install
```

### Running Tests

```bash
# Run all tests
composer test

# Run with coverage
composer test:coverage

# Run specific test
./vendor/bin/phpunit tests/FirestoreAdapterTest.php
```

### Static Analysis

```bash
# Run PHPStan
composer phpstan

# Check code style
composer cs:check

# Fix code style
composer cs:fix
```

### Using Firestore Emulator

```bash
# Start emulator
docker run -d -p 8080:8080 \
  -e FIRESTORE_PROJECT_ID=test-project \
  google/cloud-sdk:emulators \
  gcloud beta emulators firestore start --host-port=0.0.0.0:8080

# Set environment variable
export FIRESTORE_EMULATOR_HOST=localhost:8080

# Run tests
composer test
```

## Coding Standards

### Code Style

We follow PSR-12 and Symfony coding standards. Use PHP CS Fixer to ensure compliance:

```bash
composer cs:fix
```

### Static Analysis

All code must pass PHPStan level 9:

```bash
composer phpstan
```

### Type Declarations

- Always use strict types: `declare(strict_types=1);`
- Add type hints for all parameters and return types
- Use union types when appropriate
- Document complex types with PHPDoc

### Documentation

- Add PHPDoc blocks for all public methods
- Include `@param`, `@return`, and `@throws` annotations
- Explain complex logic with inline comments
- Update README.md for new features

## Testing Guidelines

### Test Coverage

- Maintain minimum 90% code coverage
- Test both happy paths and edge cases
- Test error conditions and exceptions
- Use meaningful test names: `testGetItemReturnsHitWhenCached()`

### Test Structure

```php
public function testMethodName(): void
{
    // Arrange - Set up test data
    $adapter = new FirestoreAdapter(...);

    // Act - Execute the method
    $result = $adapter->getItem('key');

    // Assert - Verify expectations
    $this->assertTrue($result->isHit());
}
```

### Integration Tests

- Use Firestore Emulator for integration tests
- Clean up test data after each test
- Test real Firestore operations
- Verify batch operations and transactions

## Commit Messages

### Format

```
<type>: <subject>

<body>

<footer>
```

### Types

- **feat**: New feature
- **fix**: Bug fix
- **docs**: Documentation changes
- **style**: Code style changes (formatting, etc)
- **refactor**: Code refactoring
- **test**: Adding or updating tests
- **chore**: Maintenance tasks

### Examples

```
feat: add support for atomic operations

Implement atomic increment/decrement operations using Firestore
transactions. This allows multiple cache updates to be atomic.

Closes #42
```

```
fix: prevent race condition in tag invalidation

Tags were not properly locked during invalidation, causing race
conditions when multiple processes invalidate simultaneously.

Fixes #38
```

## Release Process

Maintainers will handle releases following semantic versioning:

- **Major** (x.0.0): Breaking changes
- **Minor** (0.x.0): New features, backward compatible
- **Patch** (0.0.x): Bug fixes, backward compatible

## Recognition

Contributors will be recognized in:

- README.md acknowledgments
- GitHub contributors page
- Release notes for significant contributions

## Questions?

Feel free to open an issue with the `question` label or reach out to the maintainers.

Thank you for contributing!
