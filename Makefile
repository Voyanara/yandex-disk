IMAGE := yandex-disk-dev
RUN   := docker run --rm -t \
	-v "$(CURDIR)":/app \
	-v yandex-disk-vendor:/app/vendor \
	-v yandex-disk-composer:/composer \
	-w /app $(IMAGE)

.DEFAULT_GOAL := help
.PHONY: help image install update test coverage network analyse cs cs-fix rector rector-fix check shell

help: ## Show available commands
	@grep -E '^[a-z-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

image: ## Build the development Docker image
	docker build -t $(IMAGE) docker

install: image ## Install Composer dependencies
	$(RUN) composer install

update: image ## Update Composer dependencies
	$(RUN) composer update

test: ## Run the test suite
	$(RUN) composer test

coverage: ## Run the test suite with coverage and enforce the thresholds
	$(RUN) composer test:coverage

network: ## Run the contract tests against a real Disk (YANDEX_DISK_TOKEN)
	$(RUN) -e YANDEX_DISK_TOKEN composer test:network

analyse: ## Run PHPStan
	$(RUN) composer analyse

cs: ## Check code style
	$(RUN) composer cs

cs-fix: ## Fix code style
	$(RUN) composer cs:fix

rector: ## Show Rector suggestions
	$(RUN) composer rector

rector-fix: ## Apply Rector suggestions
	$(RUN) composer rector:fix

check: ## Run every check that CI runs
	$(RUN) composer check

shell: ## Open a shell in the development container
	docker run --rm -it -v "$(CURDIR)":/app -v yandex-disk-vendor:/app/vendor -v yandex-disk-composer:/composer -w /app $(IMAGE) sh
