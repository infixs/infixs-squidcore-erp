<script setup lang="ts">
import type { BadgeVariants } from "@/components/ui/badge";
import { useInvoiceLabels } from "@/composables/useInvoiceLabels";
import { useI18n } from "@/composables/useI18n";
import type { InvoiceDocumentType, InvoiceState } from "@/types/api";

const props = defineProps<{
  state: InvoiceState;
  /** Invoice issued in the test environment of the authority (SEFAZ, the national issuer). */
  homologation?: boolean;
  /** Named when the store deals with both documents. */
  document?: InvoiceDocumentType;
}>();

const { t } = useI18n();
const { stateLabel, documentLabel } = useInvoiceLabels();

const VARIANTS: Record<InvoiceState, BadgeVariants["variant"]> = {
  none: "outline",
  scheduled: "secondary",
  emitting: "secondary",
  processing: "secondary",
  authorized: "success",
  blocked: "warning",
  error: "destructive",
  denied: "destructive",
  failed: "destructive",
  cancelled: "outline",
  skipped: "outline",
};

const variant = computed(() => VARIANTS[props.state] ?? "outline");
</script>

<template>
  <span class="isce:inline-flex isce:flex-wrap isce:items-center isce:gap-1">
    <Badge v-if="document" variant="outline" data-invoice-document>{{ documentLabel(document) }}</Badge>
    <Badge :variant="variant">{{ stateLabel(state) }}</Badge>
    <Badge v-if="homologation" variant="outline">
      {{ t("invoices.test_environment", "Test environment") }}
    </Badge>
  </span>
</template>
